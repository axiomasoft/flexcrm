<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import { FxTag } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import CampaignReport, {
  type CampaignAttributionReport,
  type CampaignDeliveryItem,
} from './CampaignReport.vue'
import CampaignWizard, {
  type CampaignDraft,
  type CampaignTestSendPayload,
} from './CampaignWizard.vue'
import ConsentHistory, { type ConsentEvidenceItem } from './ConsentHistory.vue'
import SegmentBuilder, {
  type ConsentInspectPayload,
  type SegmentEvaluatePayload,
  type SegmentSavePayload,
} from './SegmentBuilder.vue'
import {
  compareEvaluatedSegments,
  computeDeliverySummaryFromItems,
  createIdempotencyKey,
  extractHttpStatus,
  isAbortError,
  isMarketingApiConfigured,
  isMarketingApiUnavailableError,
  isValidUuid,
  marketingApiFetch,
  type CampaignRecord,
  type CampaignReportFilters,
  type CampaignTestPreviewResponse,
  type MarketingChannel,
  type SegmentEvaluationResult,
  type SegmentOverlapComparison,
  type SegmentRecord,
} from './marketingRequest'

const session = useSessionStore()
const scopeKey = computed(() => JSON.stringify(session.queryScope))

const apiConfigured = ref(isMarketingApiConfigured())
const apiUnavailable = ref(false)
const apiConnected = computed(() => apiConfigured.value && !apiUnavailable.value)

const segments = ref<SegmentRecord[]>([])
const activeSegmentId = ref<string | null>(null)
const evaluation = ref<SegmentEvaluationResult | null>(null)
const previousEvaluation = ref<SegmentEvaluationResult | null>(null)
const evaluationState = ref<'idle' | 'loading' | 'ready' | 'error'>('idle')
const segmentBusy = ref(false)
const segmentError = ref('')
const forbiddenSegments = ref(false)

const consentItems = ref<ConsentEvidenceItem[]>([])
const consentRecipientId = ref('')
const consentListId = ref('')
const consentChannel = ref<'all' | MarketingChannel>('all')
const consentPurpose = ref('')
const consentLoading = ref(false)
const consentError = ref('')
const consentNextCursor = ref<string | null>(null)
const forbiddenConsents = ref(false)

const deliveryItems = ref<CampaignDeliveryItem[]>([])
const deliverySummary = ref<Record<string, number>>({
  pending: 0,
  excluded: 0,
  accepted: 0,
  confirmed: 0,
  failed: 0,
  uncertain: 0,
})
const deliveriesNextCursor = ref<string | null>(null)
const campaignAttribution = ref<CampaignAttributionReport | null>(null)
const attributionNextCursor = ref<string | null>(null)
const reportLoading = ref(false)
const reportError = ref('')
const reportErrorStatus = ref<number | null>(null)
const forbiddenReport = ref(false)
const reportFilters = ref<CampaignReportFilters>({
  from: '',
  until: '',
  channel: 'all',
  windowDays: 30,
})

const campaigns = ref<CampaignRecord[]>([])
const activeCampaignId = ref<string | null>(null)
const campaignBusy = ref(false)
const campaignError = ref('')
const campaignErrorStatus = ref<number | null>(null)
const forbiddenCampaigns = ref(false)
const campaignTestPreview = ref<CampaignTestPreviewResponse | null>(null)

const activeCampaign = computed<CampaignRecord | null>(
  () => campaigns.value.find((c) => c.id === activeCampaignId.value) ?? null,
)

const activeSegment = computed<SegmentRecord | null>(
  () => segments.value.find((s) => s.id === activeSegmentId.value) ?? null,
)

const comparison = computed<SegmentOverlapComparison | null>(() => {
  if (!evaluation.value || !previousEvaluation.value) return null
  if (evaluation.value.segmentId === previousEvaluation.value.segmentId) return null
  return compareEvaluatedSegments(previousEvaluation.value, evaluation.value)
})

const headerStatusLabel = computed(() => {
  if (forbiddenSegments.value && forbiddenConsents.value) return 'Доступ запрещён (403)'
  if (!apiConnected.value) return 'API не подключён'
  return 'Предпросмотр · отправка отключена'
})

const headerStatusType = computed<'error' | 'warning' | 'info'>(() => {
  if (forbiddenSegments.value || forbiddenConsents.value || forbiddenReport.value) return 'error'
  if (!apiConnected.value) return 'warning'
  return 'info'
})

let segmentsController: AbortController | null = null
let consentsController: AbortController | null = null
let campaignsController: AbortController | null = null
let reportController: AbortController | null = null
let segmentsSeq = 0
let consentsSeq = 0
let campaignsSeq = 0
let reportSeq = 0

function abortAll(): void {
  segmentsController?.abort()
  segmentsController = null
  consentsController?.abort()
  consentsController = null
  campaignsController?.abort()
  campaignsController = null
  reportController?.abort()
  reportController = null
}

function resetReportState(): void {
  reportSeq += 1
  reportController?.abort()
  reportController = null
  deliveryItems.value = []
  deliverySummary.value = {
    pending: 0,
    excluded: 0,
    accepted: 0,
    confirmed: 0,
    failed: 0,
    uncertain: 0,
  }
  deliveriesNextCursor.value = null
  campaignAttribution.value = null
  attributionNextCursor.value = null
  reportLoading.value = false
  reportError.value = ''
  reportErrorStatus.value = null
  forbiddenReport.value = false
}

function resetScopedState(): void {
  segmentsSeq += 1
  consentsSeq += 1
  campaignsSeq += 1
  abortAll()

  apiConfigured.value = isMarketingApiConfigured()
  apiUnavailable.value = false

  segments.value = []
  activeSegmentId.value = null
  evaluation.value = null
  previousEvaluation.value = null
  evaluationState.value = 'idle'
  segmentBusy.value = false
  segmentError.value = ''
  forbiddenSegments.value = false

  consentItems.value = []
  consentRecipientId.value = ''
  consentListId.value = ''
  consentChannel.value = 'all'
  consentPurpose.value = ''
  consentLoading.value = false
  consentError.value = ''
  consentNextCursor.value = null
  forbiddenConsents.value = false

  resetReportState()
  reportFilters.value = {
    from: '',
    until: '',
    channel: 'all',
    windowDays: 30,
  }

  campaigns.value = []
  activeCampaignId.value = null
  campaignBusy.value = false
  campaignError.value = ''
  campaignErrorStatus.value = null
  forbiddenCampaigns.value = false
  campaignTestPreview.value = null
}

async function loadSegments(): Promise<void> {
  apiConfigured.value = isMarketingApiConfigured()
  if (!apiConfigured.value) {
    apiUnavailable.value = false
    segments.value = []
    return
  }

  segmentsController?.abort()
  const controller = new AbortController()
  segmentsController = controller
  const seq = ++segmentsSeq
  const currentScope = scopeKey.value

  segmentError.value = ''
  forbiddenSegments.value = false
  apiUnavailable.value = false
  segmentBusy.value = true

  try {
    const res = await marketingApiFetch<{ data?: { items?: SegmentRecord[] } }>(
      session,
      '/api/v1/crm/marketing/segments',
      {
        signal: controller.signal,
        fallbackError: 'Не удалось загрузить список сегментов.',
      },
    )
    if (seq !== segmentsSeq || currentScope !== scopeKey.value) return
    segments.value = Array.isArray(res?.data?.items) ? res.data.items : []
    if (segments.value.length > 0 && !activeSegmentId.value) {
      activeSegmentId.value = segments.value[0]?.id ?? null
    }
  } catch (err) {
    if (seq !== segmentsSeq || currentScope !== scopeKey.value || isAbortError(err, controller.signal)) {
      return
    }
    const status = extractHttpStatus(err)
    if (status === 403) {
      forbiddenSegments.value = true
      segments.value = []
      activeSegmentId.value = null
      evaluation.value = null
      previousEvaluation.value = null
      evaluationState.value = 'error'
      segmentError.value = err instanceof Error ? err.message : 'Доступ к сегментам запрещён (403).'
      return
    }
    if (isMarketingApiUnavailableError(err)) {
      apiUnavailable.value = true
      segments.value = []
      evaluation.value = null
      evaluationState.value = 'idle'
      return
    }
    segmentError.value = err instanceof Error ? err.message : 'Не удалось загрузить сегменты.'
    evaluationState.value = 'error'
  } finally {
    if (seq === segmentsSeq && currentScope === scopeKey.value) {
      segmentBusy.value = false
    }
  }
}

async function handleSaveSegment(payload: SegmentSavePayload): Promise<void> {
  if (!apiConnected.value || forbiddenSegments.value) return

  segmentsController?.abort()
  const controller = new AbortController()
  segmentsController = controller
  const seq = ++segmentsSeq
  const currentScope = scopeKey.value

  segmentBusy.value = true
  segmentError.value = ''

  try {
    const isUpdate = Boolean(payload.segmentId && payload.expectedVersion)
    const path = isUpdate
      ? `/api/v1/crm/marketing/segments/${encodeURIComponent(payload.segmentId!)}`
      : '/api/v1/crm/marketing/segments'
    const body = isUpdate
      ? {
          expectedVersion: payload.expectedVersion,
          name: payload.name,
          rule: payload.mode === 'rules' ? payload.rule : null,
          staticContactIds: payload.mode === 'static' ? payload.staticContactIds : undefined,
        }
      : {
          name: payload.name,
          mode: payload.mode,
          rule: payload.mode === 'rules' ? payload.rule : null,
          staticContactIds: payload.mode === 'static' ? payload.staticContactIds : [],
        }

    const res = await marketingApiFetch<{ data?: SegmentRecord }>(session, path, {
      method: isUpdate ? 'PATCH' : 'POST',
      body,
      idempotencyKey: createIdempotencyKey('seg-save'),
      signal: controller.signal,
      fallbackError: 'Не удалось сохранить сегмент.',
    })
    if (seq !== segmentsSeq || currentScope !== scopeKey.value) return
    const saved = res?.data
    if (saved) {
      const idx = segments.value.findIndex((s) => s.id === saved.id)
      if (idx >= 0) segments.value[idx] = saved
      else segments.value.unshift(saved)
      activeSegmentId.value = saved.id
      evaluation.value = null
      evaluationState.value = 'idle'
    }
  } catch (err) {
    if (seq !== segmentsSeq || currentScope !== scopeKey.value || isAbortError(err, controller.signal)) {
      return
    }
    if (extractHttpStatus(err) === 403) {
      forbiddenSegments.value = true
      segments.value = []
      activeSegmentId.value = null
      evaluation.value = null
      previousEvaluation.value = null
      evaluationState.value = 'error'
    } else if (isMarketingApiUnavailableError(err)) {
      apiUnavailable.value = true
    }
    segmentError.value = err instanceof Error ? err.message : 'Не удалось сохранить сегмент.'
  } finally {
    if (seq === segmentsSeq && currentScope === scopeKey.value) {
      segmentBusy.value = false
    }
  }
}

async function handleEvaluateSegment(payload: SegmentEvaluatePayload): Promise<void> {
  if (!apiConnected.value || forbiddenSegments.value) return

  let targetSegmentId = payload.segmentId
  let targetVersion = payload.version

  if (!isValidUuid(payload.listId)) {
    segmentError.value = 'Укажите корректный UUID списка рассылки (listId) для расчёта согласий.'
    evaluationState.value = 'error'
    return
  }

  segmentsController?.abort()
  const controller = new AbortController()
  segmentsController = controller
  const seq = ++segmentsSeq
  const currentScope = scopeKey.value

  segmentBusy.value = true
  evaluationState.value = 'loading'
  segmentError.value = ''

  try {
    if (!targetSegmentId || !targetVersion) {
      const created = await marketingApiFetch<{ data?: SegmentRecord }>(
        session,
        '/api/v1/crm/marketing/segments',
        {
          method: 'POST',
          body: {
            name: payload.name || 'Черновик сегмента',
            mode: payload.mode,
            rule: payload.mode === 'rules' ? payload.rule : null,
            staticContactIds: payload.mode === 'static' ? payload.staticContactIds : [],
          },
          idempotencyKey: createIdempotencyKey('seg-create-eval'),
          signal: controller.signal,
          fallbackError: 'Не удалось сохранить сегмент перед расчётом.',
        },
      )
      if (seq !== segmentsSeq || currentScope !== scopeKey.value) return
      if (!created?.data?.id) {
        evaluationState.value = 'error'
        segmentError.value = 'Сервер не вернул сохранённый сегмент для расчёта.'
        return
      }
      targetSegmentId = created.data.id
      targetVersion = created.data.version
      activeSegmentId.value = created.data.id
      segments.value.unshift(created.data)
    }

    const res = await marketingApiFetch<{ data?: SegmentEvaluationResult }>(
      session,
      `/api/v1/crm/marketing/segments/${encodeURIComponent(targetSegmentId)}/evaluate`,
      {
        method: 'POST',
        body: {
          version: targetVersion,
          channel: payload.channel,
          purpose: payload.purpose,
          listId: payload.listId,
        },
        signal: controller.signal,
        fallbackError: 'Не удалось рассчитать состав сегмента.',
      },
    )
    if (seq !== segmentsSeq || currentScope !== scopeKey.value) return
    if (!res?.data) {
      evaluationState.value = 'error'
      segmentError.value = 'Сервер вернул пустой результат расчёта.'
      return
    }
    if (evaluation.value && evaluation.value.segmentId !== res.data.segmentId) {
      previousEvaluation.value = evaluation.value
    }
    evaluation.value = res.data
    evaluationState.value = 'ready'
  } catch (err) {
    if (seq !== segmentsSeq || currentScope !== scopeKey.value || isAbortError(err, controller.signal)) {
      return
    }
    const status = extractHttpStatus(err)
    if (status === 403) {
      forbiddenSegments.value = true
      segments.value = []
      activeSegmentId.value = null
      evaluation.value = null
      previousEvaluation.value = null
      evaluationState.value = 'error'
      segmentError.value = err instanceof Error ? err.message : 'Доступ к расчёту сегмента запрещён (403).'
      return
    }
    if (isMarketingApiUnavailableError(err)) {
      apiUnavailable.value = true
      evaluation.value = null
      evaluationState.value = 'idle'
      return
    }
    evaluationState.value = 'error'
    segmentError.value = err instanceof Error ? err.message : 'Ошибка расчёта сегмента.'
  } finally {
    if (seq === segmentsSeq && currentScope === scopeKey.value) {
      segmentBusy.value = false
    }
  }
}

async function fetchConsentHistory(opts: {
  recipientId: string
  listId: string
  channel: 'all' | MarketingChannel
  purpose: string
  cursor?: string | null
  append?: boolean
}): Promise<void> {
  if (!apiConnected.value || forbiddenConsents.value) return
  if (!isValidUuid(opts.recipientId) || !isValidUuid(opts.listId)) {
    consentError.value = 'Для загрузки истории нужны корректные UUID получателя и списка.'
    return
  }

  consentsController?.abort()
  const controller = new AbortController()
  consentsController = controller
  const seq = ++consentsSeq
  const currentScope = scopeKey.value

  consentLoading.value = true
  consentError.value = ''

  try {
    const res = await marketingApiFetch<{
      data?: { items?: ConsentEvidenceItem[]; nextCursor?: string | null }
    }>(session, '/api/v1/crm/marketing/consents', {
      query: {
        recipientId: opts.recipientId,
        listId: opts.listId,
        channel: opts.channel !== 'all' ? opts.channel : undefined,
        purpose: opts.purpose || undefined,
        cursor: opts.cursor || undefined,
        limit: 50,
      },
      signal: controller.signal,
      fallbackError: 'Не удалось загрузить историю согласий.',
    })
    if (seq !== consentsSeq || currentScope !== scopeKey.value) return
    const items = Array.isArray(res?.data?.items) ? res.data.items : []
    consentItems.value = opts.append ? [...consentItems.value, ...items] : items
    consentNextCursor.value = res?.data?.nextCursor ?? null
  } catch (err) {
    if (seq !== consentsSeq || currentScope !== scopeKey.value || isAbortError(err, controller.signal)) {
      return
    }
    const status = extractHttpStatus(err)
    if (status === 403) {
      forbiddenConsents.value = true
      consentItems.value = []
      consentNextCursor.value = null
      consentError.value = err instanceof Error ? err.message : 'Доступ к истории согласий запрещён (403).'
      return
    }
    if (isMarketingApiUnavailableError(err)) {
      apiUnavailable.value = true
      consentItems.value = []
      consentNextCursor.value = null
      return
    }
    consentError.value = err instanceof Error ? err.message : 'Не удалось загрузить историю согласий.'
  } finally {
    if (seq === consentsSeq && currentScope === scopeKey.value) {
      consentLoading.value = false
    }
  }
}

function handleSelectSegment(segmentId: string): void {
  activeSegmentId.value = segmentId || null
  if (evaluation.value && evaluation.value.segmentId !== segmentId) {
    previousEvaluation.value = evaluation.value
    evaluation.value = null
    evaluationState.value = 'idle'
  }
}

function handleInspectConsent(payload: ConsentInspectPayload): void {
  consentRecipientId.value = payload.recipientId
  consentListId.value = payload.listId
  consentChannel.value = payload.channel
  consentPurpose.value = payload.purpose
  void fetchConsentHistory({
    recipientId: payload.recipientId,
    listId: payload.listId,
    channel: payload.channel,
    purpose: payload.purpose,
  })
}

function handleConsentFilterChange(payload: { channel: 'all' | MarketingChannel; purpose: string }): void {
  consentChannel.value = payload.channel
  consentPurpose.value = payload.purpose
  if (consentRecipientId.value && consentListId.value) {
    void fetchConsentHistory({
      recipientId: consentRecipientId.value,
      listId: consentListId.value,
      channel: payload.channel,
      purpose: payload.purpose,
    })
  }
}

function handleConsentLoadMore(cursor: string): void {
  if (!consentRecipientId.value || !consentListId.value) return
  void fetchConsentHistory({
    recipientId: consentRecipientId.value,
    listId: consentListId.value,
    channel: consentChannel.value,
    purpose: consentPurpose.value,
    cursor,
    append: true,
  })
}

async function loadCampaigns(): Promise<void> {
  apiConfigured.value = isMarketingApiConfigured()
  if (!apiConfigured.value || forbiddenCampaigns.value) return

  campaignsController?.abort()
  const controller = new AbortController()
  campaignsController = controller
  const seq = ++campaignsSeq
  const currentScope = scopeKey.value

  campaignBusy.value = true
  campaignError.value = ''
  campaignErrorStatus.value = null

  try {
    const res = await marketingApiFetch<{ data?: { items?: CampaignRecord[] } }>(
      session,
      '/api/v1/crm/marketing/campaigns',
      {
        signal: controller.signal,
        fallbackError: 'Не удалось загрузить список кампаний.',
      },
    )
    if (seq !== campaignsSeq || currentScope !== scopeKey.value) return
    campaigns.value = Array.isArray(res?.data?.items) ? res.data.items : []
    if (campaigns.value.length > 0 && !activeCampaignId.value) {
      activeCampaignId.value = campaigns.value[0]?.id ?? null
    }
  } catch (err) {
    if (seq !== campaignsSeq || currentScope !== scopeKey.value || isAbortError(err, controller.signal)) {
      return
    }
    const status = extractHttpStatus(err)
    campaignErrorStatus.value = status
    if (status === 403) {
      forbiddenCampaigns.value = true
      campaigns.value = []
      activeCampaignId.value = null
      campaignTestPreview.value = null
      campaignError.value = err instanceof Error ? err.message : 'Доступ к кампаниям запрещён (403).'
      return
    }
    if (isMarketingApiUnavailableError(err)) {
      apiUnavailable.value = true
      campaigns.value = []
      campaignError.value = ''
      return
    }
    campaignError.value = err instanceof Error ? err.message : 'Не удалось загрузить кампании.'
  } finally {
    if (seq === campaignsSeq && currentScope === scopeKey.value) {
      campaignBusy.value = false
    }
  }
}

async function handleSaveCampaign(draft: CampaignDraft): Promise<void> {
  if (!apiConnected.value || forbiddenCampaigns.value) return

  campaignsController?.abort()
  const controller = new AbortController()
  campaignsController = controller
  const seq = ++campaignsSeq
  const currentScope = scopeKey.value

  campaignBusy.value = true
  campaignError.value = ''
  campaignErrorStatus.value = null

  try {
    const existing = activeCampaign.value
    const isUpdate = Boolean(existing)
    const path = isUpdate
      ? `/api/v1/crm/marketing/campaigns/${encodeURIComponent(existing!.id)}`
      : '/api/v1/crm/marketing/campaigns'
    const scheduledIso =
      draft.scheduleMode === 'scheduled' && draft.scheduledAt.trim()
        ? new Date(draft.scheduledAt).toISOString()
        : null
    const body = isUpdate
      ? {
          expectedVersion: existing!.version,
          name: draft.name.trim(),
          segmentVersion: draft.segmentVersion,
          templateRevisionId: isValidUuid(draft.templateRevisionId)
            ? draft.templateRevisionId.trim()
            : null,
          scheduledAt: scheduledIso,
        }
      : {
          name: draft.name.trim(),
          segmentId: draft.segmentId.trim(),
          segmentVersion: draft.segmentVersion,
          listId: draft.listId.trim(),
          channel: draft.channel,
          purpose: draft.purpose.trim(),
          templateRevisionId: isValidUuid(draft.templateRevisionId)
            ? draft.templateRevisionId.trim()
            : null,
          scheduledAt: scheduledIso,
        }

    const res = await marketingApiFetch<{ data?: CampaignRecord }>(session, path, {
      method: isUpdate ? 'PATCH' : 'POST',
      body,
      idempotencyKey: createIdempotencyKey('camp-save'),
      signal: controller.signal,
      fallbackError: 'Не удалось сохранить черновик кампании.',
    })
    if (seq !== campaignsSeq || currentScope !== scopeKey.value) return
    const saved = res?.data
    if (saved) {
      const idx = campaigns.value.findIndex((c) => c.id === saved.id)
      if (idx >= 0) campaigns.value[idx] = saved
      else campaigns.value.unshift(saved)
      activeCampaignId.value = saved.id
    }
  } catch (err) {
    if (seq !== campaignsSeq || currentScope !== scopeKey.value || isAbortError(err, controller.signal)) {
      return
    }
    const status = extractHttpStatus(err)
    campaignErrorStatus.value = status
    if (status === 403) {
      forbiddenCampaigns.value = true
      campaigns.value = []
      activeCampaignId.value = null
      campaignTestPreview.value = null
    } else if (isMarketingApiUnavailableError(err)) {
      apiUnavailable.value = true
    }
    campaignError.value = err instanceof Error ? err.message : 'Не удалось сохранить черновик кампании.'
  } finally {
    if (seq === campaignsSeq && currentScope === scopeKey.value) {
      campaignBusy.value = false
    }
  }
}

async function handleTestSendCampaign(fixtureId: string, payload: CampaignTestSendPayload): Promise<void> {
  const existing = activeCampaign.value
  if (!apiConnected.value || forbiddenCampaigns.value || !existing) return

  campaignsController?.abort()
  const controller = new AbortController()
  campaignsController = controller
  const seq = ++campaignsSeq
  const currentScope = scopeKey.value

  campaignBusy.value = true
  campaignError.value = ''
  campaignErrorStatus.value = null

  try {
    const res = await marketingApiFetch<{ data?: CampaignTestPreviewResponse }>(
      session,
      `/api/v1/crm/marketing/campaigns/${encodeURIComponent(existing.id)}/commands`,
      {
        method: 'POST',
        body: {
          action: 'test',
          expectedVersion: existing.version,
          fixtureId,
          variables: payload.variables,
        },
        idempotencyKey: createIdempotencyKey('camp-test'),
        signal: controller.signal,
        fallbackError: 'Не удалось выполнить тест на имитаторе.',
      },
    )
    if (seq !== campaignsSeq || currentScope !== scopeKey.value) return
    campaignTestPreview.value = res?.data ?? null
  } catch (err) {
    if (seq !== campaignsSeq || currentScope !== scopeKey.value || isAbortError(err, controller.signal)) {
      return
    }
    const status = extractHttpStatus(err)
    campaignErrorStatus.value = status
    if (status === 403) {
      forbiddenCampaigns.value = true
      campaigns.value = []
      activeCampaignId.value = null
      campaignTestPreview.value = null
    }
    campaignError.value = err instanceof Error ? err.message : 'Не удалось выполнить тест на имитаторе.'
  } finally {
    if (seq === campaignsSeq && currentScope === scopeKey.value) {
      campaignBusy.value = false
    }
  }
}

function handleSelectCampaign(campaignId: string): void {
  activeCampaignId.value = campaignId || null
  campaignTestPreview.value = null
  campaignError.value = ''
  campaignErrorStatus.value = null
  resetReportState()
}

async function loadCampaignReport(opts?: {
  appendDeliveriesCursor?: string | null
  appendAttributionCursor?: string | null
}): Promise<void> {
  const existing = activeCampaign.value
  apiConfigured.value = isMarketingApiConfigured()
  if (!apiConfigured.value || !apiConnected.value || forbiddenCampaigns.value || forbiddenReport.value || !existing) {
    return
  }

  reportController?.abort()
  const controller = new AbortController()
  reportController = controller
  const seq = ++reportSeq
  const currentScope = scopeKey.value
  const currentCampaignId = existing.id

  reportLoading.value = true
  reportError.value = ''
  reportErrorStatus.value = null

  const filters = reportFilters.value
  const isAppendDeliveries = Boolean(opts?.appendDeliveriesCursor)
  const isAppendAttribution = Boolean(opts?.appendAttributionCursor)

  try {
    const fetchDeliveries = !isAppendAttribution
      ? marketingApiFetch<{
          data?: { items?: CampaignDeliveryItem[]; nextCursor?: string | null }
        }>(session, `/api/v1/crm/marketing/campaigns/${encodeURIComponent(currentCampaignId)}/deliveries`, {
          query: {
            cursor: opts?.appendDeliveriesCursor || undefined,
            limit: 50,
          },
          signal: controller.signal,
          fallbackError: 'Не удалось загрузить статусы доставки кампании.',
        })
      : Promise.resolve(null)

    const fetchAttribution = !isAppendDeliveries
      ? marketingApiFetch<{ data?: CampaignAttributionReport }>(
          session,
          `/api/v1/crm/marketing/campaigns/${encodeURIComponent(currentCampaignId)}/attribution`,
          {
            query: {
              from: filters.from || undefined,
              until: filters.until || undefined,
              channel: filters.channel !== 'all' ? filters.channel : undefined,
              cursor: opts?.appendAttributionCursor || undefined,
              limit: 25,
            },
            signal: controller.signal,
            fallbackError: 'Не удалось загрузить аналитику атрибуции кампании.',
          },
        )
      : Promise.resolve(null)

    const [deliveriesRes, attributionRes] = await Promise.all([fetchDeliveries, fetchAttribution])
    if (
      seq !== reportSeq ||
      currentScope !== scopeKey.value ||
      activeCampaignId.value !== currentCampaignId
    ) {
      return
    }

    if (deliveriesRes) {
      const nextItems = Array.isArray(deliveriesRes?.data?.items) ? deliveriesRes.data.items : []
      deliveryItems.value = isAppendDeliveries
        ? [...deliveryItems.value, ...nextItems]
        : nextItems
      deliverySummary.value = computeDeliverySummaryFromItems(deliveryItems.value)
      deliveriesNextCursor.value = deliveriesRes?.data?.nextCursor ?? null
    }

    if (attributionRes?.data) {
      const incoming = attributionRes.data
      if (isAppendAttribution && campaignAttribution.value) {
        campaignAttribution.value = {
          ...incoming,
          items: [...campaignAttribution.value.items, ...(incoming.items ?? [])],
        }
      } else {
        campaignAttribution.value = incoming
      }
      attributionNextCursor.value = incoming.nextCursor ?? null
    }
  } catch (err) {
    if (
      seq !== reportSeq ||
      currentScope !== scopeKey.value ||
      activeCampaignId.value !== currentCampaignId ||
      isAbortError(err, controller.signal)
    ) {
      return
    }
    const status = extractHttpStatus(err)
    reportErrorStatus.value = status
    if (status === 403) {
      forbiddenReport.value = true
      deliveryItems.value = []
      deliverySummary.value = {
        pending: 0,
        excluded: 0,
        accepted: 0,
        confirmed: 0,
        failed: 0,
        uncertain: 0,
      }
      deliveriesNextCursor.value = null
      campaignAttribution.value = null
      attributionNextCursor.value = null
      reportError.value = err instanceof Error ? err.message : 'Доступ к отчёту кампании запрещён (403).'
      return
    }
    if (isMarketingApiUnavailableError(err)) {
      apiUnavailable.value = true
      deliveryItems.value = []
      deliveriesNextCursor.value = null
      campaignAttribution.value = null
      attributionNextCursor.value = null
      reportError.value = ''
      return
    }
    reportError.value = err instanceof Error ? err.message : 'Не удалось загрузить отчёт кампании.'
  } finally {
    if (seq === reportSeq && currentScope === scopeKey.value) {
      reportLoading.value = false
    }
  }
}

function handleReportFilterChange(next: CampaignReportFilters): void {
  reportFilters.value = { ...next }
  void loadCampaignReport()
}

function handleLoadMoreDeliveries(cursor: string): void {
  void loadCampaignReport({ appendDeliveriesCursor: cursor })
}

function handleLoadMoreAttribution(cursor: string): void {
  void loadCampaignReport({ appendAttributionCursor: cursor })
}

function handleRetryFailedDeliveries(_failedAttemptIds: string[]): void {
  // Honest demo mode: live retry/dispatch is disabled in MarketingScreen.
}

watch(scopeKey, () => {
  resetScopedState()
  void loadSegments()
})

onMounted(() => {
  void loadSegments()
})

onBeforeUnmount(() => {
  abortAll()
})
</script>

<template>
  <main class="marketing-screen" aria-label="Маркетинг: сегменты и согласия">
    <FxPageHeader
      title="Маркетинг: сегменты и согласия"
      description="Сборка аудитории, проверка дублей и исключение адресатов без действующего согласия."
    >
      <template #primary>
        <FxTag :type="headerStatusType" size="small" :bordered="false">
          {{ headerStatusLabel }}
        </FxTag>
        <FxButton
          v-if="apiConfigured && !forbiddenSegments"
          size="small"
          secondary
          :disabled="segmentBusy"
          @click="loadSegments"
        >
          Обновить
        </FxButton>
      </template>
    </FxPageHeader>

    <FxAlert
      v-if="!apiConnected"
      type="warning"
      title="Нет подключённого API маркетинга"
    >
      Приложение работает без подключённого сервиса маркетинга. Реальный расчёт охвата, история согласий и отправка рассылок отключены.
    </FxAlert>

    <SegmentBuilder
      :segments="segments"
      :active-segment="activeSegment"
      :evaluation="evaluation"
      :evaluation-state="evaluationState"
      :comparison="comparison"
      :api-connected="apiConnected"
      :forbidden="forbiddenSegments"
      :busy="segmentBusy"
      :error-message="segmentError"
      @save="handleSaveSegment"
      @evaluate="handleEvaluateSegment"
      @select-segment="handleSelectSegment"
      @inspect-consent="handleInspectConsent"
      @retry="loadSegments"
    />

    <ConsentHistory
      :items="consentItems"
      :recipient-id="consentRecipientId"
      :list-id="consentListId"
      :channel="consentChannel"
      :purpose="consentPurpose"
      :loading="consentLoading"
      :forbidden="forbiddenConsents"
      :api-connected="apiConnected"
      :error-message="consentError"
      :next-cursor="consentNextCursor"
      @filter-change="handleConsentFilterChange"
      @load-more="handleConsentLoadMore"
      @retry="handleConsentFilterChange({ channel: consentChannel, purpose: consentPurpose })"
    />

    <section class="marketing-screen__campaigns" aria-label="Кампании и отчёты">
      <div class="marketing-screen__campaigns-head">
        <div>
          <h2 class="marketing-screen__section-title">Кампании и отчёты</h2>
          <p class="marketing-screen__section-hint">
            Модуль запуска кампаний работает в честном режиме «Демо / без реальной отправки» и не выполняет реальную рассылку.
          </p>
        </div>
        <div class="marketing-screen__campaigns-actions">
          <FxButton
            v-if="apiConnected && !forbiddenCampaigns"
            size="small"
            secondary
            :disabled="campaignBusy"
            @click="loadCampaigns"
          >
            Загрузить кампании
          </FxButton>
          <FxButton
            v-if="apiConnected && !forbiddenCampaigns && !forbiddenReport && activeCampaign"
            size="small"
            secondary
            :disabled="reportLoading"
            @click="loadCampaignReport()"
          >
            Загрузить отчёт
          </FxButton>
        </div>
      </div>
      <CampaignWizard
        :campaigns="campaigns"
        :active-campaign="activeCampaign"
        :segments="segments"
        :active-segment="activeSegment"
        :evaluation="evaluation"
        :preview-digest="evaluation?.previewDigest ?? ''"
        :test-preview="campaignTestPreview"
        :api-connected="apiConnected"
        :demo-mode="true"
        :forbidden="forbiddenCampaigns"
        :busy="campaignBusy"
        :error-message="campaignError"
        :error-status="campaignErrorStatus"
        :scope-key="scopeKey"
        @save="handleSaveCampaign"
        @test-send="handleTestSendCampaign"
        @select-campaign="handleSelectCampaign"
        @retry="loadCampaigns"
      />
      <CampaignReport
        :items="deliveryItems"
        :summary="deliverySummary"
        :attribution="campaignAttribution"
        :show-amounts="Boolean(campaignAttribution?.revenueByCurrency !== undefined)"
        :evaluation="evaluation"
        :campaign-id="activeCampaign?.id ?? null"
        :campaign-name="activeCampaign?.name ?? ''"
        :api-connected="apiConnected"
        :demo-mode="true"
        :forbidden="forbiddenReport || forbiddenCampaigns"
        :loading="reportLoading"
        :error-message="reportError"
        :error-status="reportErrorStatus"
        :scope-key="scopeKey"
        :filters="reportFilters"
        :deliveries-next-cursor="deliveriesNextCursor"
        :attribution-next-cursor="attributionNextCursor"
        :has-more-deliveries="Boolean(deliveriesNextCursor)"
        :has-more-attribution="Boolean(attributionNextCursor)"
        @filter-change="handleReportFilterChange"
        @load-more-deliveries="handleLoadMoreDeliveries"
        @load-more-attribution="handleLoadMoreAttribution"
        @retry="loadCampaignReport()"
        @retry-failed="handleRetryFailedDeliveries"
      />
    </section>
  </main>
</template>

<style scoped lang="scss">
.marketing-screen {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
  min-width: 0;
  padding: var(--spacing-md);
}

.marketing-screen__campaigns {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  padding-top: var(--spacing-md);
  border-top: 1px solid var(--color-border);
}

.marketing-screen__campaigns-head {
  display: flex;
  flex-wrap: wrap;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--spacing-xs);
}

.marketing-screen__campaigns-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
}

.marketing-screen__section-title {
  margin: 0;
  font-size: var(--text-base);
  color: var(--color-text);
}

.marketing-screen__section-hint {
  margin: 0;
  font-size: var(--text-xs, 12px);
  color: var(--color-text-muted);
}

@include fx-respond-below($bp-mobile) {
  .marketing-screen {
    padding: var(--spacing-sm);
  }
}
</style>
