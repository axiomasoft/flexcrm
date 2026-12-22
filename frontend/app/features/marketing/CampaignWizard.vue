<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import { FxTag } from '~/components/ui/controls'
import {
  CAMPAIGN_SCHEDULE_MODE_LABELS,
  CAMPAIGN_TIMEZONES,
  DEFAULT_CAMPAIGN_DAILY_QUOTA,
  DEFAULT_FREQUENCY_LIMIT_PER_DAY,
  MARKETING_CHANNEL_LABELS,
  UNSUBSCRIBE_TOKEN,
  buildCampaignStateLabel,
  buildChannelLabel,
  buildExclusionReasonLabel,
  computeCampaignRecipientStats,
  extractTemplateVariables,
  isChannelDeferred,
  isValidPurpose,
  isValidUuid,
  renderTemplatePreview,
  type CampaignRecord,
  type CampaignScheduleMode,
  type CampaignTestPreviewResponse,
  type CampaignWizardStep,
  type MarketingChannel,
  type SegmentEvaluationResult,
  type SegmentRecord,
} from './marketingRequest'

export interface CampaignDraft {
  name: string
  segmentId: string
  segmentVersion: number
  listId: string
  channel: MarketingChannel
  purpose: string
  templateRevisionId: string
  scheduledAt: string
  scheduleMode: CampaignScheduleMode
  timezone: string
  dailyQuota: number
  frequencyLimitPerDay: number
  subject: string
  body: string
  variables: Record<string, string>
  testAddress: string
}

export interface CampaignTemplateSavePayload {
  name: string
  channel: MarketingChannel
  templateRevisionId: string
  subject: string
  body: string
  variables: string[]
  unsubscribeIncluded: boolean
}

export interface CampaignTestSendPayload {
  fixtureId: string
  testAddress: string
  variables: Record<string, string>
}

export interface CampaignStartPayload {
  previewDigest: string
  scheduleMode: CampaignScheduleMode
  scheduledAt: string
  timezone: string
  dailyQuota: number
  frequencyLimitPerDay: number
  eligibleCount: number
}

const STEPS: ReadonlyArray<{ id: CampaignWizardStep; label: string }> = [
  { id: 'channel', label: 'Канал' },
  { id: 'audience', label: 'Аудитория' },
  { id: 'email', label: 'Письмо' },
  { id: 'schedule', label: 'Расписание' },
  { id: 'review', label: 'Проверка' },
]

const QUICK_VARIABLES = [
  { token: '{{first_name}}', label: 'Имя' },
  { token: '{{company_name}}', label: 'Компания' },
  { token: '{{offer_title}}', label: 'Предложение' },
  { token: UNSUBSCRIBE_TOKEN, label: 'Отписка (обязат.)' },
] as const

const props = withDefaults(
  defineProps<{
    campaigns?: CampaignRecord[]
    activeCampaign?: CampaignRecord | null
    segments?: SegmentRecord[]
    activeSegment?: SegmentRecord | null
    evaluation?: SegmentEvaluationResult | null
    previewDigest?: string
    remainingPending?: number
    testPreview?: CampaignTestPreviewResponse | null
    apiConnected?: boolean
    demoMode?: boolean
    forbidden?: boolean
    busy?: boolean
    errorMessage?: string
    errorStatus?: number | null
    scopeKey?: string
    initialChannel?: MarketingChannel
    initialListId?: string
    initialDigestMismatch?: boolean
  }>(),
  {
    campaigns: () => [],
    activeCampaign: null,
    segments: () => [],
    activeSegment: null,
    evaluation: null,
    previewDigest: '',
    remainingPending: undefined,
    testPreview: null,
    apiConnected: false,
    demoMode: true,
    forbidden: false,
    busy: false,
    errorMessage: '',
    errorStatus: null,
    scopeKey: '',
    initialChannel: 'email',
    initialListId: '',
    initialDigestMismatch: false,
  },
)

const emit = defineEmits<{
  save: [draft: CampaignDraft]
  saveTemplate: [payload: CampaignTemplateSavePayload]
  testSend: [fixtureId: string, payload: CampaignTestSendPayload]
  start: [previewDigest: string, payload: CampaignStartPayload]
  pause: []
  selectCampaign: [campaignId: string]
  retry: []
  close: [draft: CampaignDraft]
}>()

function createDefaultDraft(): CampaignDraft {
  return {
    name: '',
    segmentId: props.activeSegment?.id ?? '',
    segmentVersion: props.activeSegment?.version ?? 1,
    listId: props.evaluation?.listId ?? props.initialListId ?? '',
    channel: props.initialChannel,
    purpose: props.evaluation?.purpose ?? 'marketing_newsletter',
    templateRevisionId: '',
    scheduledAt: '',
    scheduleMode: 'manual',
    timezone: 'Europe/Moscow',
    dailyQuota: DEFAULT_CAMPAIGN_DAILY_QUOTA,
    frequencyLimitPerDay: DEFAULT_FREQUENCY_LIMIT_PER_DAY,
    subject: 'Предложение для {{first_name}}',
    body: `Здравствуйте, {{first_name}}!\n\nПодготовили для вас материалы от компании.\n\nОтписаться от рассылки: ${UNSUBSCRIBE_TOKEN}`,
    variables: {
      first_name: '',
    },
    testAddress: '',
  }
}

const draft = ref<CampaignDraft>(createDefaultDraft())
const activeStep = ref<CampaignWizardStep>('channel')
const fixtureId = ref('simulator-fixture-1')
const mobilePreviewOpen = ref(false)
const closedNotice = ref(false)
const savedTemplateNotice = ref('')
const bodyEditorRef = ref<HTMLTextAreaElement | null>(null)
const savedEditorSelection = ref<{ start: number; end: number }>({ start: 0, end: 0 })

function applyCampaignToDraft(campaign: CampaignRecord): void {
  draft.value = {
    ...draft.value,
    name: campaign.name,
    segmentId: campaign.segmentId,
    segmentVersion: campaign.segmentVersion,
    listId: campaign.listId,
    channel: campaign.channel,
    purpose: campaign.purpose,
    templateRevisionId: campaign.templateRevisionId ?? '',
    scheduledAt: campaign.scheduledAt ? campaign.scheduledAt.slice(0, 16) : '',
    scheduleMode: campaign.scheduledAt ? 'scheduled' : draft.value.scheduleMode,
  }
}

function resetWizardState(): void {
  draft.value = createDefaultDraft()
  activeStep.value = 'channel'
  fixtureId.value = 'simulator-fixture-1'
  mobilePreviewOpen.value = false
  closedNotice.value = false
  savedTemplateNotice.value = ''
  savedEditorSelection.value = { start: 0, end: 0 }
}

watch(
  () => props.scopeKey,
  (next, prev) => {
    if (next !== prev) {
      resetWizardState()
    }
  },
)

watch(
  () => props.activeCampaign,
  (campaign) => {
    if (campaign && !props.forbidden) {
      applyCampaignToDraft(campaign)
    }
  },
)

watch(
  () => props.activeSegment,
  (segment) => {
    if (segment && !draft.value.segmentId && !props.forbidden) {
      draft.value.segmentId = segment.id
      draft.value.segmentVersion = segment.version
    }
  },
)

watch(
  () => props.evaluation,
  (ev) => {
    if (ev && !props.forbidden) {
      if (!draft.value.segmentId) draft.value.segmentId = ev.segmentId
      if (!draft.value.listId) draft.value.listId = ev.listId
      if (!draft.value.purpose) draft.value.purpose = ev.purpose
    }
  },
)

const isDemoOrOffline = computed(() => props.demoMode || !props.apiConnected)
const smsBlocked = computed(() => isChannelDeferred(draft.value.channel))

const detectedVariables = computed(() => {
  const fromSubject = extractTemplateVariables(draft.value.subject)
  const fromBody = extractTemplateVariables(draft.value.body)
  return Array.from(new Set([...fromSubject, ...fromBody]))
})

const renderedSubject = computed(() =>
  renderTemplatePreview(draft.value.subject, draft.value.variables),
)

const renderedBody = computed(() =>
  renderTemplatePreview(draft.value.body, draft.value.variables),
)

const missingVariables = computed(() =>
  Array.from(
    new Set([...renderedSubject.value.missingVariables, ...renderedBody.value.missingVariables]),
  ),
)

const hasUnsubscribe = computed(() => renderedBody.value.hasUnsubscribe)

const effectivePreviewDigest = computed(
  () => props.previewDigest || props.evaluation?.previewDigest || '',
)

const recipientStats = computed(() => computeCampaignRecipientStats(props.evaluation))

const quotaExceeded = computed(
  () =>
    draft.value.dailyQuota < 1 ||
    (props.evaluation !== null && recipientStats.value.eligibleCount > draft.value.dailyQuota),
)

const frequencyLimitInvalid = computed(
  () => !Number.isFinite(draft.value.frequencyLimitPerDay) || draft.value.frequencyLimitPerDay < 1,
)

const scheduleMissing = computed(
  () => draft.value.scheduleMode === 'scheduled' && draft.value.scheduledAt.trim().length === 0,
)

const excludedRecipients = computed(() => {
  if (!props.evaluation || props.forbidden) return []
  return props.evaluation.excluded
})

const duplicateRecipients = computed(() => {
  if (!props.evaluation || props.forbidden) return []
  return props.evaluation.duplicates
})

const eligibleRecipients = computed(() => {
  if (!props.evaluation || props.forbidden) return []
  return props.evaluation.eligible
})

const channelOptions = computed(() =>
  (Object.keys(MARKETING_CHANNEL_LABELS) as MarketingChannel[]).map((value) => {
    const deferred = isChannelDeferred(value)
    return {
      value,
      deferred,
      label: deferred
        ? `${MARKETING_CHANNEL_LABELS[value]} (отложен — недоступен)`
        : `${MARKETING_CHANNEL_LABELS[value]} (имитатор / демо)`,
    }
  }),
)

const scheduleModeOptions = computed(() =>
  (Object.keys(CAMPAIGN_SCHEDULE_MODE_LABELS) as CampaignScheduleMode[]).map((value) => ({
    value,
    label: CAMPAIGN_SCHEDULE_MODE_LABELS[value],
  })),
)

const scheduledSummaryLabel = computed(() => {
  if (draft.value.scheduleMode === 'now') {
    return `Сразу после подтверждения (${draft.value.timezone})`
  }
  if (draft.value.scheduleMode === 'manual') {
    return `Ручной запуск позже (${draft.value.timezone})`
  }
  if (!draft.value.scheduledAt.trim()) {
    return `Дата не указана (${draft.value.timezone})`
  }
  return `${draft.value.scheduledAt.replace('T', ' ')} (${draft.value.timezone})`
})

const blockers = computed<string[]>(() => {
  const list: string[] = []
  if (props.forbidden) {
    list.push('Доступ к кампаниям запрещён (403).')
    return list
  }
  if (draft.value.name.trim().length === 0) {
    list.push('Укажите название кампании.')
  }
  if (smsBlocked.value) {
    list.push('Канал SMS отложен и недоступен для отправки.')
  }
  if (!isValidUuid(draft.value.segmentId)) {
    list.push('Укажите корректный UUID сегмента аудитории.')
  }
  if (!isValidUuid(draft.value.listId)) {
    list.push('Укажите корректный UUID списка согласий (listId).')
  }
  if (!isValidPurpose(draft.value.purpose)) {
    list.push('Укажите корректный идентификатор цели рассылки (латиница, цифры, _ . -).')
  }
  if (!isValidUuid(draft.value.templateRevisionId)) {
    list.push('Укажите корректный UUID утверждённой ревизии шаблона.')
  }
  if (!hasUnsubscribe.value) {
    list.push(`В письме отсутствует обязательная ссылка отписки (${UNSUBSCRIBE_TOKEN}).`)
  }
  if (missingVariables.value.length > 0) {
    list.push(`Не заполнены переменные шаблона: ${missingVariables.value.join(', ')}.`)
  }
  if (scheduleMissing.value) {
    list.push('Выберите дату и время для запланированной рассылки.')
  }
  if (frequencyLimitInvalid.value) {
    list.push('Ограничение частоты должно быть не меньше 1 сообщения на адресата в день.')
  }
  if (draft.value.dailyQuota < 1) {
    list.push('Дневная квота должна быть положительным числом.')
  } else if (props.evaluation && recipientStats.value.eligibleCount > draft.value.dailyQuota) {
    list.push(
      `Превышена дневная квота: допущено ${recipientStats.value.eligibleCount} при лимите ${draft.value.dailyQuota}.`,
    )
  }
  if (recipientStats.value.revokedCount > 0) {
    list.push(
      `Обнаружено отозванное согласие у ${recipientStats.value.revokedCount} адресатов: они исключены из предпросмотра, запуск заблокирован до пересчёта аудитории.`,
    )
  }
  if (props.initialDigestMismatch) {
    list.push('Отпечаток предпросмотра изменился — выполните повторный расчёт и подтверждение.')
  }
  return list
})

const canSaveDraft = computed(
  () =>
    props.apiConnected &&
    !props.forbidden &&
    !props.busy &&
    draft.value.name.trim().length > 0 &&
    isValidUuid(draft.value.segmentId) &&
    isValidUuid(draft.value.listId) &&
    isValidPurpose(draft.value.purpose),
)

const canTestSend = computed(
  () =>
    props.apiConnected &&
    !props.demoMode &&
    !props.forbidden &&
    !props.busy &&
    isValidUuid(draft.value.templateRevisionId) &&
    fixtureId.value.trim().length > 0 &&
    missingVariables.value.length === 0 &&
    hasUnsubscribe.value,
)

const canStart = computed(
  () =>
    props.apiConnected &&
    !props.demoMode &&
    !props.forbidden &&
    !props.busy &&
    blockers.value.length === 0,
)

const stepIndex = computed(() => STEPS.findIndex((s) => s.id === activeStep.value))

const modeTagLabel = computed(() => {
  if (props.forbidden) return 'Доступ запрещён (403)'
  if (isDemoOrOffline.value) return 'Демо / без реальной отправки'
  return 'Имитатор · живая рассылка отключена'
})

const modeTagType = computed<'error' | 'warning' | 'info'>(() => {
  if (props.forbidden) return 'error'
  if (isDemoOrOffline.value) return 'warning'
  return 'info'
})

const errorAlertTitle = computed(() => {
  if (props.errorStatus === 409) return 'Конфликт версии кампании (409) — ввод сохранён'
  if (props.errorStatus === 422) return 'Ошибка валидации (422) — проверьте поля'
  if (props.errorStatus === 403) return 'Доступ запрещён (403)'
  return 'Ошибка операции — ввод сохранён'
})

function cloneDraft(): CampaignDraft {
  return {
    ...draft.value,
    variables: { ...draft.value.variables },
  }
}

function goToStep(step: CampaignWizardStep): void {
  activeStep.value = step
}

function nextStep(): void {
  if (stepIndex.value < STEPS.length - 1) {
    activeStep.value = STEPS[stepIndex.value + 1]!.id
  }
}

function prevStep(): void {
  if (stepIndex.value > 0) {
    activeStep.value = STEPS[stepIndex.value - 1]!.id
  }
}

function captureEditorSelection(): void {
  const el = bodyEditorRef.value
  if (!el) return
  savedEditorSelection.value = {
    start: el.selectionStart ?? draft.value.body.length,
    end: el.selectionEnd ?? draft.value.body.length,
  }
}

async function openMobilePreview(): Promise<void> {
  captureEditorSelection()
  mobilePreviewOpen.value = true
}

async function closeMobilePreview(): Promise<void> {
  mobilePreviewOpen.value = false
  activeStep.value = 'email'
  await nextTick()
  const el = bodyEditorRef.value
  if (el) {
    el.focus()
    const maxPos = el.value.length
    const start = Math.min(savedEditorSelection.value.start, maxPos)
    const end = Math.min(savedEditorSelection.value.end, maxPos)
    el.setSelectionRange(start, end)
  }
}

async function insertToken(token: string): Promise<void> {
  captureEditorSelection()
  const body = draft.value.body
  const start = Math.min(savedEditorSelection.value.start, body.length)
  const end = Math.min(savedEditorSelection.value.end, body.length)
  draft.value.body = `${body.slice(0, start)}${token}${body.slice(end)}`
  const nextPos = start + token.length
  savedEditorSelection.value = { start: nextPos, end: nextPos }
  await nextTick()
  const el = bodyEditorRef.value
  if (el) {
    el.focus()
    el.setSelectionRange(nextPos, nextPos)
  }
}

function handleSelectSegment(event: Event): void {
  const target = event.target as HTMLSelectElement
  const seg = props.segments.find((s) => s.id === target.value)
  if (!seg) return
  draft.value.segmentId = seg.id
  draft.value.segmentVersion = seg.version
}

function handleSelectCampaign(event: Event): void {
  const target = event.target as HTMLSelectElement
  emit('selectCampaign', target.value)
}

function handleSave(): void {
  if (!canSaveDraft.value) return
  closedNotice.value = false
  emit('save', cloneDraft())
}

function handleSaveTemplate(): void {
  if (props.forbidden) return
  const payload: CampaignTemplateSavePayload = {
    name: draft.value.name.trim() || 'Черновик шаблона',
    channel: draft.value.channel,
    templateRevisionId: draft.value.templateRevisionId.trim(),
    subject: draft.value.subject,
    body: draft.value.body,
    variables: detectedVariables.value,
    unsubscribeIncluded: hasUnsubscribe.value,
  }
  savedTemplateNotice.value = `Шаблон «${payload.name}» подготовлен к сохранению.`
  emit('saveTemplate', payload)
}

function handleTestSend(): void {
  if (!canTestSend.value) return
  emit('testSend', fixtureId.value.trim(), {
    fixtureId: fixtureId.value.trim(),
    testAddress: draft.value.testAddress.trim(),
    variables: { ...draft.value.variables },
  })
}

function handleStart(): void {
  if (!canStart.value) return
  emit('start', effectivePreviewDigest.value, {
    previewDigest: effectivePreviewDigest.value,
    scheduleMode: draft.value.scheduleMode,
    scheduledAt: draft.value.scheduledAt,
    timezone: draft.value.timezone,
    dailyQuota: draft.value.dailyQuota,
    frequencyLimitPerDay: draft.value.frequencyLimitPerDay,
    eligibleCount: recipientStats.value.eligibleCount,
  })
}

function handlePause(): void {
  if (props.forbidden || isDemoOrOffline.value || props.busy) return
  emit('pause')
}

function handleClose(): void {
  closedNotice.value = true
  emit('close', cloneDraft())
}

function onKeydown(event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    if (mobilePreviewOpen.value) {
      void closeMobilePreview()
      return
    }
    handleClose()
  }
}

function setVariable(key: string, value: string): void {
  draft.value.variables = {
    ...draft.value.variables,
    [key]: value,
  }
}
</script>

<template>
  <section
    class="campaign-wizard"
    aria-label="Мастер кампании и редактор письма"
    :data-state="forbidden ? 'forbidden' : isDemoOrOffline ? 'demo' : 'ready'"
    :data-step="activeStep"
    :data-mobile-preview="mobilePreviewOpen ? 'open' : 'closed'"
    tabindex="-1"
    @keydown="onKeydown"
  >
    <header class="campaign-wizard__header">
      <div>
        <h2>Мастер кампании и редактор письма</h2>
        <p class="campaign-wizard__subtitle">
          Проверка получателей, текста письма, отписки, квоты и расписания перед запуском.
        </p>
      </div>
      <div class="campaign-wizard__header-actions">
        <FxTag :type="modeTagType" size="small" :bordered="false">
          {{ modeTagLabel }}
        </FxTag>
        <FxButton size="small" secondary @click="handleClose">
          Закрыть (черновик сохранится)
        </FxButton>
      </div>
    </header>

    <FxAlert v-if="forbidden" type="error" title="Доступ к кампаниям запрещён (403)">
      Недостаточно прав для просмотра и редактирования кампаний в текущей роли. Данные скрыты (fail-closed).
    </FxAlert>

    <template v-else>
      <FxAlert
        v-if="isDemoOrOffline"
        type="warning"
        title="Демо / без реальной отправки"
      >
        Живой транспорт и отправка писем отключены. Вы можете редактировать черновик, проверять переменные и предпросмотр — реальные отправки не выполняются.
      </FxAlert>

      <FxAlert
        v-if="errorMessage"
        type="error"
        :title="errorAlertTitle"
        retry-label="Повторить"
        @retry="emit('retry')"
      >
        {{ errorMessage }}
      </FxAlert>

      <FxAlert v-if="closedNotice" type="info" title="Черновик сохранён">
        Закрытие мастера не сбрасывает введённые данные («{{ draft.name || 'Без названия' }}»). Вы можете продолжить редактирование.
      </FxAlert>

      <div v-if="campaigns.length > 0" class="campaign-wizard__selector">
        <label for="campaign-select">Сохранённая кампания</label>
        <select
          id="campaign-select"
          :value="activeCampaign?.id ?? ''"
          @change="handleSelectCampaign"
        >
          <option value="">Новый черновик</option>
          <option v-for="camp in campaigns" :key="camp.id" :value="camp.id">
            {{ camp.name }} · {{ buildCampaignStateLabel(camp.state) }} (v{{ camp.version }})
          </option>
        </select>
      </div>

      <!-- Separate mobile preview screen preserving editing cursor position -->
      <div
        v-if="mobilePreviewOpen"
        class="campaign-wizard__mobile-preview"
        data-testid="campaign-mobile-preview"
        aria-label="Предпросмотр письма"
      >
        <div class="campaign-wizard__mobile-preview-bar">
          <strong>Предпросмотр письма</strong>
          <FxButton size="small" secondary @click="closeMobilePreview">
            Вернуться к редактированию
          </FxButton>
        </div>
        <div class="campaign-wizard__preview-card">
          <div class="campaign-wizard__preview-meta">
            <span>Канал: <strong>{{ buildChannelLabel(draft.channel) }}</strong></span>
            <span>Время: <strong>{{ scheduledSummaryLabel }}</strong></span>
            <span>Допущено: <strong>{{ recipientStats.eligibleCount }}</strong></span>
            <span>Исключено: <strong>{{ recipientStats.excludedCount }}</strong></span>
          </div>
          <p class="campaign-wizard__preview-subject">
            <strong>Тема:</strong> {{ renderedSubject.text }}
          </p>
          <pre class="campaign-wizard__preview-body">{{ renderedBody.text }}</pre>
          <p v-if="!hasUnsubscribe" class="campaign-wizard__inline-error" role="alert">
            Отсутствует обязательная ссылка отписки {{ UNSUBSCRIBE_TOKEN }}.
          </p>
        </div>
      </div>

      <template v-else>
        <nav class="campaign-wizard__steps" aria-label="Шаги мастера кампании">
          <button
            v-for="(step, idx) in STEPS"
            :key="step.id"
            type="button"
            class="campaign-wizard__step"
            :class="{ 'is-active': activeStep === step.id }"
            :aria-current="activeStep === step.id ? 'step' : undefined"
            @click="goToStep(step.id)"
          >
            <span class="campaign-wizard__step-num">{{ idx + 1 }}</span>
            <span>{{ step.label }}</span>
          </button>
        </nav>

        <!-- Step 1: Channel -->
        <div v-show="activeStep === 'channel'" class="campaign-wizard__panel" data-testid="step-channel">
          <div class="campaign-wizard__grid">
            <label class="campaign-wizard__field">
              <span>Название кампании</span>
              <input
                v-model="draft.name"
                type="text"
                name="campaignName"
                placeholder="Весенняя рассылка"
              />
            </label>

            <label class="campaign-wizard__field">
              <span>Канал доставки</span>
              <select v-model="draft.channel" name="campaignChannel">
                <option
                  v-for="opt in channelOptions"
                  :key="opt.value"
                  :value="opt.value"
                >
                  {{ opt.label }}
                </option>
              </select>
            </label>

            <label class="campaign-wizard__field">
              <span>Цель рассылки (purpose)</span>
              <input
                v-model="draft.purpose"
                type="text"
                name="campaignPurpose"
                placeholder="marketing_newsletter"
              />
            </label>
          </div>

          <FxAlert v-if="smsBlocked" type="error" title="Канал SMS недоступен">
            Отправка SMS отложена: живой SMS-транспорт закрыт, доступен только локальный предпросмотр шаблона. Запуск кампании заблокирован.
          </FxAlert>

          <p class="campaign-wizard__deferred-note">
            Отложенные направления (недоступны): <strong>SMS-рассылка</strong>, <strong>рекламные аудитории</strong> и <strong>генератор продаж</strong>.
          </p>
        </div>

        <!-- Step 2: Audience -->
        <div v-show="activeStep === 'audience'" class="campaign-wizard__panel" data-testid="step-audience">
          <div class="campaign-wizard__split">
            <div class="campaign-wizard__box" data-testid="real-audience-box">
              <h3>Реальная аудитория (сегмент)</h3>
              <label v-if="segments.length > 0" class="campaign-wizard__field">
                <span>Выбрать сегмент</span>
                <select :value="draft.segmentId" @change="handleSelectSegment">
                  <option value="">— выберите сегмент —</option>
                  <option v-for="seg in segments" :key="seg.id" :value="seg.id">
                    {{ seg.name }} (v{{ seg.version }})
                  </option>
                </select>
              </label>

              <div class="campaign-wizard__grid">
                <label class="campaign-wizard__field">
                  <span>UUID сегмента</span>
                  <input
                    v-model="draft.segmentId"
                    type="text"
                    name="segmentId"
                    placeholder="0193f1a0-..."
                  />
                </label>
                <label class="campaign-wizard__field">
                  <span>Версия сегмента</span>
                  <input
                    v-model.number="draft.segmentVersion"
                    type="number"
                    min="1"
                    name="segmentVersion"
                  />
                </label>
                <label class="campaign-wizard__field">
                  <span>UUID списка согласий (listId)</span>
                  <input
                    v-model="draft.listId"
                    type="text"
                    name="listId"
                    placeholder="0193f1a0-..."
                  />
                </label>
              </div>

              <div v-if="evaluation" class="campaign-wizard__metrics">
                <span>Допущено: <strong>{{ recipientStats.eligibleCount }}</strong></span>
                <span>Дубли: <strong>{{ recipientStats.duplicateCount }}</strong></span>
                <span>Исключено: <strong>{{ recipientStats.excludedCount }}</strong></span>
                <span>Отозвано согласие: <strong>{{ recipientStats.revokedCount }}</strong></span>
              </div>
              <p v-else class="campaign-wizard__muted">
                Расчёт аудитории ещё не выполнялся. Вымышленный охват не отображается.
              </p>
            </div>

            <div class="campaign-wizard__box campaign-wizard__box--test" data-testid="test-audience-box">
              <h3>Тестовый адрес (отдельно от реальной аудитории)</h3>
              <p class="campaign-wizard__muted">
                Тестовая проверка выполняется только на фикстуре имитатора и никогда не затрагивает реальных получателей.
              </p>
              <label class="campaign-wizard__field">
                <span>Тестовый адрес / получатель</span>
                <input
                  v-model="draft.testAddress"
                  type="text"
                  name="testAddress"
                  placeholder="qa@example.test"
                />
              </label>
              <label class="campaign-wizard__field">
                <span>ID фикстуры имитатора</span>
                <input
                  v-model="fixtureId"
                  type="text"
                  name="fixtureId"
                  placeholder="simulator-fixture-1"
                />
              </label>
            </div>
          </div>
        </div>

        <!-- Step 3: Email Editor -->
        <div v-show="activeStep === 'email'" class="campaign-wizard__panel" data-testid="step-email">
          <div class="campaign-wizard__grid">
            <label class="campaign-wizard__field">
              <span>UUID ревизии шаблона</span>
              <input
                v-model="draft.templateRevisionId"
                type="text"
                name="templateRevisionId"
                placeholder="UUID утверждённого шаблона"
              />
            </label>
            <label class="campaign-wizard__field">
              <span>Тема письма</span>
              <input
                v-model="draft.subject"
                type="text"
                name="emailSubject"
                placeholder="Тема с переменными {{first_name}}"
              />
            </label>
          </div>

          <div class="campaign-wizard__tokens" aria-label="Быстрая вставка переменных">
            <span class="campaign-wizard__muted">Вставить переменную:</span>
            <button
              v-for="item in QUICK_VARIABLES"
              :key="item.token"
              type="button"
              class="campaign-wizard__token-chip"
              @click="insertToken(item.token)"
            >
              {{ item.label }} <code>{{ item.token }}</code>
            </button>
          </div>

          <label class="campaign-wizard__field">
            <span>Текст письма</span>
            <textarea
              ref="bodyEditorRef"
              v-model="draft.body"
              name="emailBody"
              rows="7"
              placeholder="Введите текст письма и добавьте обязательную ссылку {{unsubscribe_url}}"
              @blur="captureEditorSelection"
              @keyup="captureEditorSelection"
              @mouseup="captureEditorSelection"
              @click="captureEditorSelection"
            />
          </label>

          <p v-if="!hasUnsubscribe" class="campaign-wizard__inline-error" role="alert">
            Обязательная ссылка отписки отсутствует. Добавьте <code>{{ UNSUBSCRIBE_TOKEN }}</code>.
          </p>

          <div v-if="detectedVariables.length > 0" class="campaign-wizard__vars">
            <h3>Значения переменных для предпросмотра</h3>
            <div class="campaign-wizard__grid">
              <label
                v-for="key in detectedVariables"
                :key="key"
                class="campaign-wizard__field"
              >
                <span><code>&#123;&#123;{{ key }}&#125;&#125;</code></span>
                <input
                  :value="draft.variables[key] ?? ''"
                  type="text"
                  :data-var="key"
                  :placeholder="`Значение для ${key}`"
                  @input="setVariable(key, ($event.target as HTMLInputElement).value)"
                />
              </label>
            </div>
          </div>

          <div class="campaign-wizard__editor-actions">
            <FxButton size="small" secondary @click="openMobilePreview">
              Открыть предпросмотр
            </FxButton>
            <FxButton size="small" secondary @click="handleSaveTemplate">
              Сохранить как шаблон
            </FxButton>
          </div>
          <p v-if="savedTemplateNotice" class="campaign-wizard__muted" role="status">
            {{ savedTemplateNotice }}
          </p>
        </div>

        <!-- Step 4: Schedule -->
        <div v-show="activeStep === 'schedule'" class="campaign-wizard__panel" data-testid="step-schedule">
          <div class="campaign-wizard__grid">
            <label class="campaign-wizard__field">
              <span>Режим запуска</span>
              <select v-model="draft.scheduleMode" name="scheduleMode">
                <option
                  v-for="opt in scheduleModeOptions"
                  :key="opt.value"
                  :value="opt.value"
                >
                  {{ opt.label }}
                </option>
              </select>
            </label>

            <label v-if="draft.scheduleMode === 'scheduled'" class="campaign-wizard__field">
              <span>Дата и время отправки</span>
              <input
                v-model="draft.scheduledAt"
                type="datetime-local"
                name="scheduledAt"
              />
            </label>

            <label class="campaign-wizard__field">
              <span>Часовой пояс</span>
              <select v-model="draft.timezone" name="timezone">
                <option v-for="tz in CAMPAIGN_TIMEZONES" :key="tz" :value="tz">
                  {{ tz }}
                </option>
              </select>
            </label>

            <label class="campaign-wizard__field">
              <span>Дневная квота кампании</span>
              <input
                v-model.number="draft.dailyQuota"
                type="number"
                min="1"
                name="dailyQuota"
              />
            </label>

            <label class="campaign-wizard__field">
              <span>Лимит частоты (писем/сутки на адресата)</span>
              <input
                v-model.number="draft.frequencyLimitPerDay"
                type="number"
                min="1"
                name="frequencyLimitPerDay"
              />
            </label>
          </div>

          <FxAlert v-if="quotaExceeded" type="error" title="Превышена дневная квота">
            Допущено адресатов: {{ recipientStats.eligibleCount }}, лимит кампании: {{ draft.dailyQuota }}. Увеличьте квоту или сузьте сегмент.
          </FxAlert>
        </div>

        <!-- Step 5: Review & Confirm -->
        <div v-show="activeStep === 'review'" class="campaign-wizard__panel" data-testid="step-review">
          <div class="campaign-wizard__preview-card">
            <div class="campaign-wizard__preview-meta">
              <span>Канал: <strong>{{ buildChannelLabel(draft.channel) }}</strong></span>
              <span>Время: <strong>{{ scheduledSummaryLabel }}</strong></span>
              <span>Лимит частоты: <strong>{{ draft.frequencyLimitPerDay }}/сутки</strong></span>
              <span>Квота: <strong>{{ draft.dailyQuota }}</strong></span>
              <span>Адресатов к отправке: <strong>{{ recipientStats.eligibleCount }}</strong></span>
              <span>Исключено: <strong>{{ recipientStats.excludedCount }}</strong></span>
              <span>Дубли: <strong>{{ recipientStats.duplicateCount }}</strong></span>
              <span v-if="effectivePreviewDigest">
                Отпечаток: <code>{{ effectivePreviewDigest }}</code>
              </span>
              <span v-if="remainingPending !== undefined">
                Осталось в очереди: <strong>{{ remainingPending }}</strong>
              </span>
            </div>

            <p class="campaign-wizard__preview-subject">
              <strong>Тема:</strong> {{ renderedSubject.text }}
            </p>
            <pre class="campaign-wizard__preview-body">{{ renderedBody.text }}</pre>
          </div>

          <div class="campaign-wizard__recipients" data-testid="campaign-recipient-preview">
            <h3>Предпросмотр адресатов и исключений</h3>
            <FxEmptyState
              v-if="!evaluation"
              icon="mail"
              title="Состав аудитории не рассчитан"
              description="Выполните расчёт сегмента, чтобы увидеть допущенных и исключённых адресатов."
            />
            <template v-else>
              <p v-if="eligibleRecipients.length > 0" class="campaign-wizard__muted">
                Допущено к отправке: <strong>{{ recipientStats.eligibleCount }}</strong>
                <span v-if="duplicateRecipients.length > 0">
                  · Дубли адресов (исключены): <strong>{{ recipientStats.duplicateCount }}</strong>
                </span>
              </p>
              <ul v-if="excludedRecipients.length > 0" class="campaign-wizard__excluded-list">
                <li
                  v-for="item in excludedRecipients"
                  :key="item.recipientId"
                  class="campaign-wizard__excluded-item"
                >
                  <code>{{ item.recipientId }}</code>
                  <FxTag
                    size="small"
                    :bordered="false"
                    :type="item.reason === 'consent_revoked' ? 'error' : 'warning'"
                  >
                    {{ buildExclusionReasonLabel(item.reason, item.detail) }}
                  </FxTag>
                </li>
              </ul>
              <p v-else class="campaign-wizard__muted">Исключённых адресатов в текущей выборке нет.</p>
            </template>
          </div>

          <div
            v-if="blockers.length > 0"
            class="campaign-wizard__blockers"
            data-testid="campaign-blockers"
            role="alert"
          >
            <strong>Запуск заблокирован:</strong>
            <ul>
              <li v-for="msg in blockers" :key="msg">{{ msg }}</li>
            </ul>
          </div>

          <div v-if="testPreview" class="campaign-wizard__preview-card" data-testid="simulator-test-preview">
            <strong>Ответ имитатора ({{ testPreview.fixtureId }})</strong>
            <p class="campaign-wizard__muted">
              Живой транспорт заблокирован: {{ testPreview.liveTransportBlocked ? 'да' : 'нет' }}
              <span v-if="testPreview.smsParts !== undefined"> · Частей SMS: {{ testPreview.smsParts }}</span>
            </p>
            <pre class="campaign-wizard__preview-body">{{ testPreview.previewBody }}</pre>
          </div>
        </div>

        <footer class="campaign-wizard__footer">
          <div class="campaign-wizard__nav-actions">
            <FxButton size="small" secondary :disabled="stepIndex === 0" @click="prevStep">
              Назад
            </FxButton>
            <FxButton
              v-if="stepIndex < STEPS.length - 1"
              size="small"
              secondary
              @click="nextStep"
            >
              Далее
            </FxButton>
          </div>

          <div class="campaign-wizard__submit-actions">
            <FxButton
              size="small"
              secondary
              :disabled="!canSaveDraft"
              @click="handleSave"
            >
              Сохранить черновик
            </FxButton>
            <FxButton
              size="small"
              secondary
              :disabled="!canTestSend"
              @click="handleTestSend"
            >
              Тест на имитаторе
            </FxButton>
            <FxButton
              size="small"
              :disabled="!canStart"
              @click="handleStart"
            >
              {{ isDemoOrOffline ? 'Запуск отключён (демо)' : 'Запустить кампанию' }}
            </FxButton>
            <FxButton
              size="small"
              secondary
              :disabled="isDemoOrOffline || busy"
              @click="handlePause"
            >
              Пауза
            </FxButton>
          </div>
        </footer>
      </template>
    </template>
  </section>
</template>

<style scoped lang="scss">
.campaign-wizard {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background: var(--color-bg-elevated);
  padding: var(--spacing-md);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  min-width: 0;
  outline: none;
}

.campaign-wizard__header {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-xs);

  h2 {
    margin: 0;
    font-size: var(--text-lg, 18px);
    color: var(--color-text);
  }
}

.campaign-wizard__subtitle {
  margin: var(--spacing-2xs) 0 0;
  font-size: var(--text-sm);
  color: var(--color-text-muted);
}

.campaign-wizard__header-actions {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}

.campaign-wizard__selector {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
  font-size: var(--text-sm);

  select {
    min-width: 240px;
    padding: var(--spacing-xs) var(--spacing-sm);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-text);
  }
}

.campaign-wizard__steps {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
  border-bottom: 1px solid var(--color-border);
  padding-bottom: var(--spacing-xs);
}

.campaign-wizard__step {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 6px 12px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg);
  color: var(--color-text-muted);
  font-size: var(--text-sm);
  cursor: pointer;

  &.is-active {
    border-color: var(--color-primary, #2563eb);
    color: var(--color-text);
    font-weight: 600;
  }
}

.campaign-wizard__step-num {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  border-radius: 999px;
  background: var(--color-border);
  font-size: var(--text-xs, 12px);
}

.campaign-wizard__panel {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.campaign-wizard__grid {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
  gap: var(--spacing-sm);
}

.campaign-wizard__split {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(280px, 1fr));
  gap: var(--spacing-sm);
}

.campaign-wizard__box {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-sm);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);

  h3 {
    margin: 0;
    font-size: var(--text-sm);
    color: var(--color-text);
  }
}

.campaign-wizard__box--test {
  border-style: dashed;
}

.campaign-wizard__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);

  input,
  select,
  textarea {
    padding: var(--spacing-xs) var(--spacing-sm);
    border: 1px solid var(--color-border-strong);
    border-radius: var(--radius-md);
    background: var(--color-bg-elevated);
    color: var(--color-text);
    font-size: var(--text-sm);
    font-family: inherit;
  }

  textarea {
    resize: vertical;
  }
}

.campaign-wizard__tokens {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
}

.campaign-wizard__token-chip {
  border: 1px solid var(--color-border-strong);
  border-radius: var(--radius-md);
  background: var(--color-bg);
  color: var(--color-text);
  padding: 4px 8px;
  font-size: var(--text-xs, 12px);
  cursor: pointer;
}

.campaign-wizard__editor-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.campaign-wizard__vars {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);

  h3 {
    margin: 0;
    font-size: var(--text-sm);
    color: var(--color-text);
  }
}

.campaign-wizard__metrics {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-sm);
  font-size: var(--text-sm);
  color: var(--color-text);
}

.campaign-wizard__preview-card {
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  padding: var(--spacing-sm);
  background: var(--color-bg);
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.campaign-wizard__preview-meta {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-sm);
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);

  strong {
    color: var(--color-text);
  }
}

.campaign-wizard__preview-subject {
  margin: 0;
  font-size: var(--text-sm);
  color: var(--color-text);
}

.campaign-wizard__preview-body {
  margin: 0;
  padding: var(--spacing-sm);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  border: 1px solid var(--color-border);
  white-space: pre-wrap;
  overflow-wrap: anywhere;
  font-size: var(--text-sm);
  color: var(--color-text);
  font-family: inherit;
}

.campaign-wizard__recipients {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);

  h3 {
    margin: 0;
    font-size: var(--text-sm);
    color: var(--color-text);
  }
}

.campaign-wizard__excluded-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.campaign-wizard__excluded-item {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
  padding: 6px var(--spacing-xs);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  font-size: var(--text-xs, 12px);
}

.campaign-wizard__blockers {
  border: 1px solid var(--color-error, #dc2626);
  border-radius: var(--radius-md);
  padding: var(--spacing-sm);
  font-size: var(--text-sm);
  color: var(--color-text);

  ul {
    margin: 6px 0 0;
    padding-left: 18px;
  }
}

.campaign-wizard__mobile-preview {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.campaign-wizard__mobile-preview-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
}

.campaign-wizard__footer {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
  padding-top: var(--spacing-sm);
  border-top: 1px solid var(--color-border);
}

.campaign-wizard__nav-actions,
.campaign-wizard__submit-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.campaign-wizard__muted,
.campaign-wizard__deferred-note {
  margin: 0;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

.campaign-wizard__inline-error {
  margin: 0;
  font-size: var(--text-xs, 12px);
  color: var(--color-error, #dc2626);
}

@include fx-respond-below($bp-mobile) {
  .campaign-wizard {
    padding: var(--spacing-sm);
  }

  .campaign-wizard__footer {
    flex-direction: column;
    align-items: stretch;
  }
}
</style>
