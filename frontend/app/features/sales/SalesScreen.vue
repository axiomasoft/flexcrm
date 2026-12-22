<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxNameModal from '~/components/ui/FxNameModal.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSheet from '~/components/ui/FxSheet.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxInput, FxSelect, FxTable, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import {
  createSalesApi,
  extractSalesValidationDetails,
  formatMinorAmount,
  formatWaitTime,
  getSalesErrorMessage,
  isConversationRestricted,
  isSalesAbortError,
  isSalesConflict,
  isSalesForbidden,
  isSalesNetworkError,
  isSalesUnprocessable,
  newSalesIdempotencyKey,
  parseMajorToMinorString,
  type LeadMode,
  type QualificationOutcome,
  type QualificationSource,
  type SalesApi,
  type SalesConversationRow,
  type SalesDealCapabilities,
  type SalesDealClosePreview,
  type SalesDealRow,
  type SalesDealSort,
  type SalesDealStageSummary,
  type SalesDealView,
  type SalesLeadRow,
  type SalesLostReasonOption,
  type SalesMeta,
  type SalesPipelineSummary,
  type SalesRequestRow,
  type SalesSortDir,
  type SalesTab,
  type SalesTimelineEntryRow,
  type SavedViewItem,
} from './ClientPicker.vue'
import type { DealTimelineEntry } from './ActivityTimeline.vue'
import DealList from './DealList.vue'
import DealPanel, { type DealClosePreview, type DealRecord, type DealStageSummary } from './DealPanel.vue'
import DealPipeline from './DealPipeline.vue'
import PipelineSettings from './PipelineSettings.vue'
import QualificationSheet from './QualificationSheet.vue'

interface SalesNotice {
  type: 'success' | 'info' | 'warning' | 'error'
  text: string
  retry?: () => void
}

interface PendingDealTransition {
  deal: SalesDealRow
  targetStage: SalesDealStageSummary
  missingFields: string[]
  needsLostReason: boolean
}

const TAB_ITEMS: readonly { id: SalesTab; label: string; entityType: string; icon: string }[] = [
  { id: 'deals', label: 'Сделки', entityType: 'sales.deal', icon: 'kanban' },
  { id: 'requests', label: 'Обращения', entityType: 'sales.request', icon: 'list' },
  { id: 'conversations', label: 'Входящие', entityType: 'crm.conversation', icon: 'messages' },
  { id: 'leads', label: 'Лиды', entityType: 'crm.lead', icon: 'flag' },
]

const DEAL_STATUS_OPTIONS: { value: 'open' | 'won' | 'lost'; label: string }[] = [
  { value: 'open', label: 'В работе' },
  { value: 'won', label: 'Выиграны' },
  { value: 'lost', label: 'Проиграны' },
]

const DEAL_CURRENCY_OPTIONS: { value: string; label: string }[] = [
  { value: 'RUB', label: 'RUB (₽)' },
  { value: 'USD', label: 'USD ($)' },
  { value: 'EUR', label: 'EUR (€)' },
]

const LEAD_MODE_OPTIONS: readonly { value: LeadMode; label: string; hint: string }[] = [
  { value: 'enabled', label: 'Классический (с лидами)', hint: 'Обращение → Лид → Сделка' },
  { value: 'graceful_drain', label: 'Прямой (graceful drain)', hint: 'Обращение → Сделка, старые лиды дорабатываются' },
  { value: 'batch_convert_to_deals', label: 'Пакетная конверсия', hint: 'Обращение → Сделка + пакетный перевод лидов' },
]

function parseTab(raw: unknown, viewRaw?: unknown): SalesTab {
  if (raw === 'deals' || raw === 'requests' || raw === 'conversations' || raw === 'leads') return raw
  if (viewRaw === 'pipeline' || viewRaw === 'list') return 'deals'
  return 'requests'
}

function parseDealView(raw: unknown): SalesDealView {
  return raw === 'list' ? 'list' : 'pipeline'
}

function parseDealStatus(raw: unknown): 'open' | 'won' | 'lost' | null {
  if (raw === 'open' || raw === 'won' || raw === 'lost') return raw
  return null
}

function parseDealSort(raw: unknown): SalesDealSort {
  if (raw === 'title' || raw === 'amount_minor' || raw === 'created_at' || raw === 'updated_at' || raw === 'id') {
    return raw
  }
  return 'updated_at'
}

function parseSortDir(raw: unknown): SalesSortDir {
  return raw === 'asc' ? 'asc' : 'desc'
}

function toStageSummary(s: SalesDealStageSummary): DealStageSummary {
  return {
    id: s.id,
    pipeline_id: s.pipeline_id,
    code: s.code,
    name: s.name,
    semantics: s.semantics,
    sort_order: s.sort_order,
    color_hex: s.color_hex,
    win_probability: s.win_probability,
    default_forecast_category: s.default_forecast_category,
    required_fields: s.required_fields ?? [],
    deal_count: s.deal_count ?? 0,
    total_amount_minor:
      typeof s.total_amount_minor === 'number'
        ? s.total_amount_minor
        : typeof s.total_amount_minor === 'string' && /^\d+$/.test(s.total_amount_minor)
          ? Number(s.total_amount_minor)
          : undefined,
  }
}

function toDealRecord(d: SalesDealRow): DealRecord {
  return {
    id: d.id,
    pipeline_id: d.pipeline_id,
    stage_id: d.stage_id,
    status: d.status,
    title: d.title,
    amount_minor: d.amount_minor,
    currency: d.currency ?? 'RUB',
    version: d.version,
    lost_reason_id: d.lost_reason_id ?? null,
    owner_id: d.owner_id ?? null,
    sourceRef: d.sourceRef ?? null,
  }
}

const route = useRoute()
const router = useRouter()
const session = useSessionStore()

let scopeController = new AbortController()
let tabRequestSeq = 0
let dealsMetaSeq = 0
let dealDetailSeq = 0
let dealTimelineSeq = 0
let closePreviewSeq = 0
let savedViewsSeq = 0
let viewRequestSeq = 0
const api = shallowRef<SalesApi>(createSalesApi({ signal: scopeController.signal }))

const activeTab = ref<SalesTab>(parseTab(route.query.tab, route.query.view))
const activeDealView = ref<SalesDealView>(parseDealView(route.query.view))
const activeViewId = ref<string | null>(
  typeof route.query.viewId === 'string' && route.query.viewId ? route.query.viewId : null,
)
const selectedDealId = ref<string | null>(
  typeof route.query.deal === 'string' && route.query.deal ? route.query.deal : null,
)

const meta = ref<SalesMeta>({
  lead_mode: 'enabled',
  can_manage_lead_mode: false,
  open_legacy_leads_count: 0,
})
const leadModeBusy = ref(false)

const loading = ref(false)
const loadError = ref<string | null>(null)
const tabForbidden = ref<string | null>(null)
const notice = ref<SalesNotice | null>(null)

const requests = ref<SalesRequestRow[]>([])
const conversations = ref<SalesConversationRow[]>([])
const leads = ref<SalesLeadRow[]>([])

const pipelines = ref<SalesPipelineSummary[]>([])
const selectedPipelineId = ref<string | null>(
  typeof route.query.pipeline === 'string' && route.query.pipeline ? route.query.pipeline : null,
)
const dealSearchInput = ref<string>(typeof route.query.q === 'string' ? route.query.q : '')
const dealSearch = ref<string>(typeof route.query.q === 'string' ? route.query.q : '')
const dealStatusFilter = ref<'open' | 'won' | 'lost' | null>(parseDealStatus(route.query.status))
const dealSort = ref<SalesDealSort>(parseDealSort(route.query.sort))
const dealDir = ref<SalesSortDir>(parseSortDir(route.query.dir))
const deals = ref<SalesDealRow[]>([])
const dealStages = ref<SalesDealStageSummary[]>([])
const dealsAmountRedacted = ref(false)
const dealsCapabilities = ref<SalesDealCapabilities>({
  can_manage_pipeline: false,
  can_move_stage: true,
  can_create_deal: true,
  can_edit_deal: true,
  can_reopen_deal: false,
})
const lostReasons = ref<SalesLostReasonOption[]>([])
const movingDealId = ref<string | null>(null)

const selectedDeal = ref<DealRecord | null>(null)
const dealPanelBusy = ref(false)
const dealPanelError = ref<string | null>(null)
const dealPanelErrorStatus = ref<number | null>(null)
const dealPanelValidationDetails = ref<string[]>([])
const dealPanelForbidden = ref(false)
const dealClosePreview = ref<DealClosePreview | null>(null)
const dealClosePreviewError = ref<string | null>(null)
const dealClosePreviewForbidden = ref(false)
const dealTimeline = ref<DealTimelineEntry[]>([])
const dealTimelineCursor = ref<{ id: string; occurred_at: string } | null>(null)
const dealTimelineLoading = ref(false)
const dealTimelineError = ref<string | null>(null)
const dealTimelineForbidden = ref(false)
const dealTimelineActionable = ref<boolean | null>(null)
const dealTimelineSource = ref<string | null>(null)
const showNextActivityPrompt = ref(false)
const nextActivityBusy = ref(false)
const nextActivityError = ref<string | null>(null)
const nextActivityForbidden = ref(false)
const nextActivityValidationDetails = ref<string[]>([])
const nextActivityInitialType = ref<'call' | 'meeting' | 'email'>('call')
const nextActivitySuccessSeq = ref(0)
const completingActivityId = ref<string | null>(null)
const noteBusy = ref(false)
const noteError = ref<string | null>(null)
const noteSuccessSeq = ref(0)

const pendingTransition = ref<PendingDealTransition | null>(null)
const transitionLostReasonId = ref<string | null>(null)
const transitionLostReasonManual = ref<string>('')
const transitionAmountInput = ref<string>('')
const transitionTitleInput = ref<string>('')
const transitionBusy = ref(false)
const transitionError = ref<string | null>(null)

const createDealOpen = ref(false)
const createDealTitle = ref('')
const createDealPipelineId = ref<string | null>(null)
const createDealAmount = ref('')
const createDealCurrency = ref('RUB')
const createDealBusy = ref(false)
const createDealError = ref<string | null>(null)
const pipelineSettingsOpen = ref(false)

const savedViews = ref<SavedViewItem[]>([])
const savedViewsLoading = ref(false)
const savedViewRows = ref<Record<string, unknown>[] | null>(null)
const savedViewMaskedFields = ref<string[]>([])
const savedViewFlsError = ref<string | null>(null)
const savedViewError = ref<string | null>(null)
const saveViewModalOpen = ref(false)
const saveViewBusy = ref(false)
const saveViewError = ref<string | undefined>(undefined)

const claimingNext = ref(false)
const claimingId = ref<string | null>(null)

const sheetOpen = ref(false)
const sheetSource = ref<QualificationSource | null>(null)
let sheetTriggerEl: HTMLElement | null = null

const currentTabMeta = computed(
  () => TAB_ITEMS.find((t) => t.id === activeTab.value) ?? TAB_ITEMS[0]!,
)

const effectiveLeadMode = computed<LeadMode>(() => {
  if (meta.value.lead_mode) return meta.value.lead_mode
  return meta.value.lead_mode_enabled === false ? 'graceful_drain' : 'enabled'
})

const canManageLeadMode = computed(() => meta.value.can_manage_lead_mode === true)

const leadModeBadgeLabel = computed(() =>
  effectiveLeadMode.value === 'enabled'
    ? 'Классический путь: Обращение → Лид → Сделка'
    : `Прямой путь (${effectiveLeadMode.value}): Обращение → Сделка`,
)

const savedViewOptions = computed(() =>
  savedViews.value.map((v) => ({
    value: v.id,
    label: v.title,
  })),
)

const pipelineOptions = computed(() =>
  pipelines.value.map((p) => ({
    value: p.id,
    label: p.name,
  })),
)

const lostReasonOptions = computed(() =>
  lostReasons.value
    .filter((r) => r.entity_scope === 'deal' || r.entity_scope === 'all')
    .map((r) => ({ value: r.id, label: r.name })),
)

const dealPanelStages = computed<DealStageSummary[]>(() =>
  dealStages.value.map(toStageSummary),
)

const visibleDeals = computed<SalesDealRow[]>(() => {
  if (activeTab.value === 'deals' && savedViewRows.value !== null) {
    return savedViewRows.value as unknown as SalesDealRow[]
  }
  return deals.value
})

const canCreateDeals = computed(
  () => !tabForbidden.value && dealsCapabilities.value.can_create_deal !== false,
)

const canMoveDealStages = computed(
  () => !tabForbidden.value && dealsCapabilities.value.can_move_stage !== false,
)

const hasActiveDealFilters = computed(
  () =>
    Boolean(selectedPipelineId.value) ||
    Boolean(dealSearch.value.trim()) ||
    Boolean(dealStatusFilter.value),
)

const visibleRequests = computed<SalesRequestRow[]>(() => {
  if (activeTab.value === 'requests' && savedViewRows.value !== null) {
    return savedViewRows.value as unknown as SalesRequestRow[]
  }
  return requests.value
})

const visibleConversations = computed<SalesConversationRow[]>(() => {
  if (activeTab.value === 'conversations' && savedViewRows.value !== null) {
    return savedViewRows.value as unknown as SalesConversationRow[]
  }
  return conversations.value
})

const visibleLeads = computed<SalesLeadRow[]>(() => {
  if (activeTab.value === 'leads' && savedViewRows.value !== null) {
    return savedViewRows.value as unknown as SalesLeadRow[]
  }
  return leads.value
})

const surfaceState = computed<'pending' | 'empty' | 'error' | 'ready'>(() => {
  if (loading.value) return 'pending'
  if (tabForbidden.value) return 'ready'
  if (loadError.value) return 'error'
  if (savedViewFlsError.value) return 'ready'
  if (activeTab.value === 'deals') {
    if (activeDealView.value === 'pipeline' && dealStages.value.length > 0) return 'ready'
    return visibleDeals.value.length ? 'ready' : 'empty'
  }
  if (activeTab.value === 'requests') return visibleRequests.value.length ? 'ready' : 'empty'
  if (activeTab.value === 'conversations') return visibleConversations.value.length ? 'ready' : 'empty'
  return visibleLeads.value.length ? 'ready' : 'empty'
})

function forbiddenCopyForTab(tab: SalesTab): string {
  if (tab === 'deals') {
    return 'Доступ к сделкам и воронке запрещён (403). Данные и действия скрыты.'
  }
  if (tab === 'conversations') {
    return 'Доступ к входящим диалогам запрещён (403). Содержимое и фрагменты переписки скрыты.'
  }
  if (tab === 'leads') {
    return 'Доступ к лидам запрещён (403).'
  }
  return 'Доступ к обращениям запрещён (403).'
}

function clearRowsForTab(tab: SalesTab): void {
  if (tab === 'deals') {
    deals.value = []
    dealStages.value = []
    dealsAmountRedacted.value = false
    dealsCapabilities.value = {
      can_manage_pipeline: false,
      can_move_stage: false,
      can_create_deal: false,
      can_edit_deal: false,
      can_reopen_deal: false,
    }
    selectedDeal.value = null
    pendingTransition.value = null
    createDealOpen.value = false
    pipelineSettingsOpen.value = false
  } else if (tab === 'requests') requests.value = []
  else if (tab === 'conversations') conversations.value = []
  else leads.value = []
}

function clearDealSubState(): void {
  dealTimelineSeq++
  closePreviewSeq++
  dealPanelError.value = null
  dealPanelErrorStatus.value = null
  dealPanelValidationDetails.value = []
  dealPanelForbidden.value = false
  dealClosePreview.value = null
  dealClosePreviewError.value = null
  dealClosePreviewForbidden.value = false
  dealTimeline.value = []
  dealTimelineCursor.value = null
  dealTimelineLoading.value = false
  dealTimelineError.value = null
  dealTimelineForbidden.value = false
  dealTimelineActionable.value = null
  dealTimelineSource.value = null
  showNextActivityPrompt.value = false
  nextActivityBusy.value = false
  nextActivityError.value = null
  nextActivityForbidden.value = false
  nextActivityValidationDetails.value = []
  nextActivityInitialType.value = 'call'
  completingActivityId.value = null
  noteBusy.value = false
  noteError.value = null
}

function resetScopeState(): void {
  scopeController.abort()
  scopeController = new AbortController()
  tabRequestSeq++
  dealsMetaSeq++
  dealDetailSeq++
  dealTimelineSeq++
  closePreviewSeq++
  savedViewsSeq++
  viewRequestSeq++
  api.value = createSalesApi({ signal: scopeController.signal })

  requests.value = []
  conversations.value = []
  leads.value = []
  pipelines.value = []
  deals.value = []
  dealStages.value = []
  dealsAmountRedacted.value = false
  dealsCapabilities.value = {
    can_manage_pipeline: false,
    can_move_stage: true,
    can_create_deal: true,
    can_edit_deal: true,
    can_reopen_deal: false,
  }
  lostReasons.value = []
  selectedPipelineId.value = null
  dealSearchInput.value = ''
  dealSearch.value = ''
  dealStatusFilter.value = null
  dealSort.value = 'updated_at'
  dealDir.value = 'desc'
  movingDealId.value = null
  selectedDeal.value = null
  selectedDealId.value = null
  dealPanelBusy.value = false
  clearDealSubState()
  pendingTransition.value = null
  transitionLostReasonId.value = null
  transitionLostReasonManual.value = ''
  transitionAmountInput.value = ''
  transitionTitleInput.value = ''
  transitionBusy.value = false
  transitionError.value = null
  createDealOpen.value = false
  createDealTitle.value = ''
  createDealPipelineId.value = null
  createDealAmount.value = ''
  createDealCurrency.value = 'RUB'
  createDealBusy.value = false
  createDealError.value = null
  pipelineSettingsOpen.value = false

  savedViews.value = []
  savedViewRows.value = null
  savedViewMaskedFields.value = []
  savedViewFlsError.value = null
  savedViewError.value = null
  loadError.value = null
  tabForbidden.value = null
  notice.value = null
  meta.value = {
    lead_mode: 'enabled',
    can_manage_lead_mode: false,
    open_legacy_leads_count: 0,
  }
  sheetOpen.value = false
  sheetSource.value = null
  saveViewModalOpen.value = false
  saveViewError.value = undefined
  claimingNext.value = false
  claimingId.value = null
  leadModeBusy.value = false
  loading.value = false
  savedViewsLoading.value = false
}

function mergeMeta(incoming: SalesMeta): void {
  if (!incoming || Object.keys(incoming).length === 0) return
  meta.value = {
    ...meta.value,
    ...incoming,
  }
}

async function syncQuery(
  tab: SalesTab,
  viewId: string | null,
  options?: { dealView?: SalesDealView; dealId?: string | null; omitTabWhenDeals?: boolean },
): Promise<void> {
  const nextQuery: Record<string, unknown> = {
    ...route.query,
    viewId: viewId ?? undefined,
  }
  if (options?.omitTabWhenDeals && tab === 'deals') {
    // Preserve clean /sales?view=pipeline|list URLs coming from section aliases.
    nextQuery.tab = undefined
  } else {
    nextQuery.tab = tab
  }
  if (tab === 'deals' || options?.dealView) {
    nextQuery.view = options?.dealView ?? activeDealView.value
  }
  if (options && 'dealId' in options) {
    nextQuery.deal = options.dealId ?? undefined
  }
  const sameTab = route.query.tab === nextQuery.tab
  const sameViewId = route.query.viewId === nextQuery.viewId
  const sameView = route.query.view === nextQuery.view
  const sameDeal = route.query.deal === nextQuery.deal
  if (sameTab && sameViewId && sameView && sameDeal) return
  await router.replace({
    query: nextQuery as Record<string, string | string[] | undefined>,
    hash: route.hash,
  })
}

async function loadDealsMeta(): Promise<void> {
  const seq = ++dealsMetaSeq
  const signal = scopeController.signal
  const [pipeRes, reasonRes] = await Promise.allSettled([
    api.value.listPipelines(signal),
    api.value.listLostReasons(signal),
  ])
  if (seq !== dealsMetaSeq || signal.aborted) return
  if (pipeRes.status === 'fulfilled') {
    pipelines.value = pipeRes.value.filter(
      (p) => !p.entity_type || p.entity_type === 'deal' || p.entity_type === 'both',
    )
    if (!createDealPipelineId.value) {
      const def = pipelines.value.find((p) => p.is_default) ?? pipelines.value[0]
      if (def) createDealPipelineId.value = def.id
    }
  }
  if (reasonRes.status === 'fulfilled') {
    lostReasons.value = reasonRes.value
  }
}

async function loadTabData(): Promise<void> {
  const tab = activeTab.value
  const seq = ++tabRequestSeq
  const signal = scopeController.signal
  loading.value = true
  loadError.value = null
  tabForbidden.value = null
  try {
    if (tab === 'deals') {
      const res = await api.value.listDeals(
        {
          pipeline_id: selectedPipelineId.value,
          status: dealStatusFilter.value,
          search: dealSearch.value.trim() || null,
          sort: dealSort.value,
          dir: dealDir.value,
          limit: 50,
        },
        signal,
      )
      if (seq !== tabRequestSeq || signal.aborted) return
      deals.value = res.data
      dealStages.value = Array.isArray(res.meta?.stages) ? res.meta.stages : []
      dealsAmountRedacted.value = res.meta?.amount_redacted === true
      if (res.meta?.capabilities) {
        dealsCapabilities.value = {
          can_manage_pipeline: res.meta.capabilities.can_manage_pipeline === true,
          can_move_stage: res.meta.capabilities.can_move_stage !== false,
          can_create_deal: res.meta.capabilities.can_create_deal !== false,
          can_edit_deal: res.meta.capabilities.can_edit_deal !== false,
          can_reopen_deal: res.meta.capabilities.can_reopen_deal === true,
        }
      }
      if (selectedDealId.value) {
        const match = deals.value.find((d) => d.id === selectedDealId.value)
        if (match) {
          selectedDeal.value = toDealRecord(match)
        } else {
          void refreshDealDetail(selectedDealId.value)
        }
        void loadDealTimeline(selectedDealId.value)
      }
    } else if (tab === 'requests') {
      const res = await api.value.listRequests(signal)
      if (seq !== tabRequestSeq || signal.aborted) return
      requests.value = res.data
      mergeMeta(res.meta)
    } else if (tab === 'conversations') {
      const res = await api.value.listConversations(signal)
      if (seq !== tabRequestSeq || signal.aborted) return
      conversations.value = res.data
      mergeMeta(res.meta)
    } else {
      const res = await api.value.listLeads(signal)
      if (seq !== tabRequestSeq || signal.aborted) return
      leads.value = res.data
      mergeMeta(res.meta)
    }
  } catch (err) {
    if (seq !== tabRequestSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      // Fail closed: wipe any stale rows and close qualification drawer / deal panel for this forbidden tab.
      clearRowsForTab(tab)
      savedViewRows.value = null
      savedViewMaskedFields.value = []
      sheetOpen.value = false
      sheetSource.value = null
      tabForbidden.value = forbiddenCopyForTab(tab)
      return
    }
    loadError.value = getSalesErrorMessage(err, 'Не удалось загрузить данные продаж.')
  } finally {
    if (seq === tabRequestSeq) loading.value = false
  }
}

async function selectDealView(nextView: SalesDealView): Promise<void> {
  if (activeDealView.value === nextView) return
  activeDealView.value = nextView
  await syncQuery(activeTab.value, activeViewId.value, {
    dealView: nextView,
    omitTabWhenDeals: !route.query.tab,
  })
}

async function onPipelineChange(pipelineId: string | null): Promise<void> {
  selectedPipelineId.value = pipelineId || null
  if (activeTab.value === 'deals') {
    await loadTabData()
  }
}

async function onDealStatusChange(status: 'open' | 'won' | 'lost' | null): Promise<void> {
  dealStatusFilter.value = status || null
  if (activeTab.value === 'deals') {
    await loadTabData()
  }
}

async function applyDealSearch(): Promise<void> {
  dealSearch.value = dealSearchInput.value.trim()
  if (activeTab.value === 'deals') {
    await loadTabData()
  }
}

async function resetDealFilters(): Promise<void> {
  selectedPipelineId.value = null
  dealSearchInput.value = ''
  dealSearch.value = ''
  dealStatusFilter.value = null
  if (activeTab.value === 'deals') {
    await loadTabData()
  }
}

async function onDealSort(field: SalesDealSort): Promise<void> {
  if (dealSort.value === field) {
    dealDir.value = dealDir.value === 'asc' ? 'desc' : 'asc'
  } else {
    dealSort.value = field
    dealDir.value = field === 'title' ? 'asc' : 'desc'
  }
  await loadTabData()
}

function missingRequiredFields(deal: SalesDealRow, stage: SalesDealStageSummary): string[] {
  const missing: string[] = []
  for (const field of stage.required_fields ?? []) {
    const val = deal[field]
    if (val === null || val === undefined || (typeof val === 'string' && !val.trim())) {
      missing.push(field)
    }
  }
  return missing
}

function requestDealStageMove(payload: {
  deal: SalesDealRow
  targetStageId: string
  method: 'drag' | 'keyboard' | 'menu'
}): void {
  if (!canMoveDealStages.value || movingDealId.value) return
  const targetStage = dealStages.value.find((s) => s.id === payload.targetStageId)
  if (!targetStage || targetStage.id === payload.deal.stage_id) return
  const missingFields = missingRequiredFields(payload.deal, targetStage)
  const needsLostReason = targetStage.semantics === 'lost'
  if (missingFields.length > 0 || needsLostReason) {
    pendingTransition.value = {
      deal: payload.deal,
      targetStage,
      missingFields,
      needsLostReason,
    }
    transitionLostReasonId.value = lostReasonOptions.value[0]?.value ?? null
    transitionLostReasonManual.value = ''
    transitionAmountInput.value =
      payload.deal.amount_minor !== undefined && payload.deal.amount_minor !== null
        ? String(payload.deal.amount_minor)
        : ''
    transitionTitleInput.value = payload.deal.title
    transitionError.value = null
    return
  }
  void executeDealStageMove(payload.deal, targetStage)
}

async function executeDealStageMove(
  deal: SalesDealRow,
  targetStage: SalesDealStageSummary,
  extra?: { lostReasonId?: string; patchFields?: Record<string, unknown>; idempotencyKey?: string },
): Promise<boolean> {
  if (movingDealId.value) return false
  const signal = scopeController.signal
  const snapshot = deals.value.map((d) => ({ ...d }))
  const prevSelected = selectedDeal.value ? { ...selectedDeal.value } : null
  const previousStageId = deal.stage_id
  let activeVersion = deal.version

  movingDealId.value = deal.id
  notice.value = null
  dealPanelError.value = null
  transitionError.value = null

  // Optimistic update so both source and target stage sums/counts react immediately.
  deals.value = deals.value.map((d) =>
    d.id === deal.id
      ? {
          ...d,
          ...(extra?.patchFields ?? {}),
          stage_id: targetStage.id,
          status: targetStage.semantics,
        }
      : d,
  )
  if (selectedDeal.value?.id === deal.id) {
    selectedDeal.value = {
      ...selectedDeal.value,
      stage_id: targetStage.id,
      status: targetStage.semantics,
    }
  }

  try {
    if (extra?.patchFields && Object.keys(extra.patchFields).length > 0) {
      const updated = await api.value.updateDeal(
        deal.id,
        {
          version: activeVersion,
          ...extra.patchFields,
        },
        newSalesIdempotencyKey(),
        signal,
      )
      if (signal.aborted) return false
      if (typeof updated?.version === 'number') activeVersion = updated.version
    }

    const moved = await api.value.moveDealStage(
      deal.id,
      {
        stage_id: targetStage.id,
        version: activeVersion,
        ...(extra?.lostReasonId ? { lost_reason_id: extra.lostReasonId } : {}),
      },
      extra?.idempotencyKey ?? newSalesIdempotencyKey('deal-stage'),
      signal,
    )
    if (signal.aborted) return false

    deals.value = deals.value.map((d) =>
      d.id === deal.id
        ? {
            ...d,
            ...moved,
            stage_id: moved?.stage_id ?? targetStage.id,
            status: (moved?.status as SalesDealRow['status']) ?? targetStage.semantics,
            version: typeof moved?.version === 'number' ? moved.version : activeVersion + 1,
          }
        : d,
    )
    if (selectedDeal.value?.id === deal.id) {
      const refreshed = deals.value.find((d) => d.id === deal.id)
      if (refreshed) selectedDeal.value = toDealRecord(refreshed)
    }
    notice.value = {
      type: 'success',
      text: `Сделка «${deal.title}» переведена на стадию «${targetStage.name}».`,
    }
    return true
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return false
    // Roll back deal to its original stage/version/position so column sums & counts recover.
    deals.value = snapshot
    selectedDeal.value = prevSelected
    const originalDeal = snapshot.find((d) => d.id === deal.id) ?? deal
    const rollbackMsg = isSalesForbidden(err)
      ? 'Недостаточно прав для смены стадии сделки (403). Позиция восстановлена.'
      : isSalesConflict(err)
        ? `Конфликт версии при переносе «${deal.title}» (409). Позиция восстановлена, обновите данные.`
        : isSalesNetworkError(err)
          ? `Нет соединения при переносе «${deal.title}». Позиция восстановлена.`
          : `${getSalesErrorMessage(err, 'Не удалось перенести сделку.')} Позиция восстановлена.`
    notice.value = {
      type: isSalesConflict(err) ? 'warning' : 'error',
      text: rollbackMsg,
      retry: isSalesConflict(err)
        ? () => { void loadTabData() }
        : !isSalesForbidden(err) && previousStageId !== targetStage.id
          ? () => { void executeDealStageMove(originalDeal, targetStage, extra) }
          : undefined,
    }
    if (selectedDeal.value?.id === deal.id) {
      dealPanelError.value = rollbackMsg
      dealPanelErrorStatus.value = isSalesConflict(err) ? 409 : isSalesUnprocessable(err) ? 422 : null
    }
    transitionError.value = rollbackMsg
    return false
  } finally {
    if (!signal.aborted) movingDealId.value = null
  }
}

async function submitPendingTransition(): Promise<void> {
  const pending = pendingTransition.value
  if (!pending || transitionBusy.value) return
  transitionError.value = null

  const patchFields: Record<string, unknown> = {}
  if (pending.missingFields.includes('amount_minor')) {
    const minor = parseMajorToMinorString(transitionAmountInput.value)
    if (!minor) {
      transitionError.value = 'Укажите корректную сумму (целое число или до 2 знаков после запятой).'
      return
    }
    patchFields.amount_minor = minor
  }
  if (pending.missingFields.includes('title')) {
    if (!transitionTitleInput.value.trim()) {
      transitionError.value = 'Название сделки обязательно.'
      return
    }
    patchFields.title = transitionTitleInput.value.trim()
  }

  let lostReasonId: string | undefined
  if (pending.needsLostReason) {
    lostReasonId = transitionLostReasonId.value || transitionLostReasonManual.value.trim() || undefined
    if (!lostReasonId) {
      transitionError.value = 'Укажите причину проигрыша сделки.'
      return
    }
  }

  transitionBusy.value = true
  try {
    const ok = await executeDealStageMove(pending.deal, pending.targetStage, {
      lostReasonId,
      patchFields: Object.keys(patchFields).length > 0 ? patchFields : undefined,
    })
    if (ok) pendingTransition.value = null
  } finally {
    transitionBusy.value = false
  }
}

function closePendingTransition(): void {
  if (transitionBusy.value) return
  pendingTransition.value = null
  transitionError.value = null
}

function openCreateDealSheet(): void {
  if (!canCreateDeals.value) return
  createDealTitle.value = ''
  createDealAmount.value = ''
  createDealCurrency.value = 'RUB'
  createDealPipelineId.value =
    selectedPipelineId.value ?? pipelines.value.find((p) => p.is_default)?.id ?? pipelines.value[0]?.id ?? null
  createDealError.value = null
  createDealOpen.value = true
}

async function submitCreateDeal(): Promise<void> {
  if (!canCreateDeals.value || createDealBusy.value) return
  const title = createDealTitle.value.trim()
  if (!title) {
    createDealError.value = 'Введите название сделки.'
    return
  }
  let amountMinor: string | undefined
  if (createDealAmount.value.trim()) {
    const parsed = parseMajorToMinorString(createDealAmount.value)
    if (!parsed) {
      createDealError.value = 'Сумма должна быть числом без лишних знаков (до 2 знаков после запятой).'
      return
    }
    amountMinor = parsed
  }
  const signal = scopeController.signal
  createDealBusy.value = true
  createDealError.value = null
  try {
    const created = await api.value.createDeal(
      {
        title,
        ...(createDealPipelineId.value ? { pipeline_id: createDealPipelineId.value } : {}),
        ...(amountMinor !== undefined ? { amount_minor: amountMinor } : {}),
        currency: createDealCurrency.value || 'RUB',
      },
      newSalesIdempotencyKey(),
      signal,
    )
    if (signal.aborted) return
    createDealOpen.value = false
    if (created?.id) {
      deals.value = [created, ...deals.value.filter((d) => d.id !== created.id)]
    }
    notice.value = { type: 'success', text: `Сделка «${title}» создана.` }
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      createDealOpen.value = false
      dealsCapabilities.value = { ...dealsCapabilities.value, can_create_deal: false }
      notice.value = { type: 'error', text: 'Недостаточно прав для создания сделки (403).' }
      return
    }
    createDealError.value = getSalesErrorMessage(err, 'Не удалось создать сделку.')
  } finally {
    if (!signal.aborted) createDealBusy.value = false
  }
}

async function openDeal(deal: SalesDealRow): Promise<void> {
  if (selectedDealId.value !== deal.id) clearDealSubState()
  selectedDealId.value = deal.id
  selectedDeal.value = toDealRecord(deal)
  dealPanelError.value = null
  dealPanelErrorStatus.value = null
  dealPanelValidationDetails.value = []
  dealPanelForbidden.value = false
  await syncQuery(activeTab.value, activeViewId.value, {
    dealView: activeDealView.value,
    dealId: deal.id,
    omitTabWhenDeals: !route.query.tab,
  })
  void loadDealTimeline(deal.id)
}

async function closeDealPanel(): Promise<void> {
  selectedDealId.value = null
  selectedDeal.value = null
  clearDealSubState()
  await syncQuery(activeTab.value, activeViewId.value, {
    dealView: activeDealView.value,
    dealId: null,
    omitTabWhenDeals: !route.query.tab,
  })
}

async function refreshDealDetail(dealId: string): Promise<void> {
  const seq = ++dealDetailSeq
  const signal = scopeController.signal
  dealPanelBusy.value = true
  dealPanelError.value = null
  dealPanelErrorStatus.value = null
  dealPanelValidationDetails.value = []
  try {
    const fresh = await api.value.getDeal(dealId, signal)
    if (seq !== dealDetailSeq || signal.aborted) return
    if (fresh) {
      dealPanelForbidden.value = false
      const exists = deals.value.some((d) => d.id === dealId)
      deals.value = exists
        ? deals.value.map((d) => (d.id === dealId ? { ...d, ...fresh } : d))
        : [fresh, ...deals.value]
      if (selectedDealId.value === dealId) selectedDeal.value = toDealRecord(fresh)
    }
  } catch (err) {
    if (seq !== dealDetailSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      dealPanelForbidden.value = true
      selectedDeal.value = null
      dealClosePreview.value = null
      dealTimeline.value = []
      dealTimelineCursor.value = null
      notice.value = { type: 'error', text: 'Доступ к карточке сделки запрещён (403).' }
      return
    }
    dealPanelError.value = getSalesErrorMessage(err, 'Не удалось обновить карточку сделки.')
  } finally {
    if (seq === dealDetailSeq) dealPanelBusy.value = false
  }
}

async function loadDealTimeline(dealId: string, options?: { append?: boolean }): Promise<void> {
  const seq = ++dealTimelineSeq
  const signal = scopeController.signal
  const append = options?.append === true
  if (append && !dealTimelineCursor.value) return
  dealTimelineLoading.value = true
  dealTimelineError.value = null
  try {
    const res = await api.value.listTimeline(
      {
        entity_type: 'deal',
        entity_id: dealId,
        actionable: dealTimelineActionable.value,
        source: dealTimelineSource.value,
        after_id: append ? dealTimelineCursor.value?.id : null,
        after_at: append ? dealTimelineCursor.value?.occurred_at : null,
        limit: 20,
      },
      signal,
    )
    if (seq !== dealTimelineSeq || signal.aborted || selectedDealId.value !== dealId) return
    dealTimelineForbidden.value = false
    const rows = res.data as SalesTimelineEntryRow[]
    dealTimeline.value = append ? [...dealTimeline.value, ...rows] : rows
    dealTimelineCursor.value = res.next_cursor
  } catch (err) {
    if (seq !== dealTimelineSeq || signal.aborted || selectedDealId.value !== dealId || isSalesAbortError(err)) {
      return
    }
    if (isSalesForbidden(err)) {
      dealTimelineForbidden.value = true
      dealTimeline.value = []
      dealTimelineCursor.value = null
      return
    }
    dealTimelineError.value = getSalesErrorMessage(err, 'Не удалось загрузить хронологию сделки.')
  } finally {
    if (seq === dealTimelineSeq) dealTimelineLoading.value = false
  }
}

async function onPanelPreviewClose(payload: {
  dealId: string
  targetStageId: string
  expectedVersion: number
}): Promise<void> {
  const seq = ++closePreviewSeq
  const signal = scopeController.signal
  dealPanelBusy.value = true
  dealClosePreviewError.value = null
  dealClosePreviewForbidden.value = false
  try {
    const preview = await api.value.previewDealClose(
      payload.dealId,
      payload.targetStageId,
      payload.expectedVersion,
      signal,
    )
    if (seq !== closePreviewSeq || signal.aborted || selectedDealId.value !== payload.dealId) return
    dealClosePreview.value = preview
  } catch (err) {
    if (seq !== closePreviewSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      dealClosePreview.value = null
      dealClosePreviewForbidden.value = true
      return
    }
    dealClosePreview.value = null
    if (isSalesConflict(err)) {
      dealPanelErrorStatus.value = 409
      dealPanelError.value = 'Версия сделки устарела (409). Обновите сделку перед закрытием.'
      return
    }
    dealClosePreviewError.value = getSalesErrorMessage(err, 'Не удалось выполнить предпросмотр закрытия сделки.')
  } finally {
    if (seq === closePreviewSeq) dealPanelBusy.value = false
  }
}

async function onPanelMoveStage(payload: {
  dealId: string
  stageId: string
  version: number
  lostReasonId?: string
  idempotencyKey: string
}): Promise<void> {
  const deal = deals.value.find((d) => d.id === payload.dealId)
  const targetStage = dealStages.value.find((s) => s.id === payload.stageId)
  if (!deal || !targetStage) return
  const ok = await executeDealStageMove(deal, targetStage, {
    lostReasonId: payload.lostReasonId,
    idempotencyKey: payload.idempotencyKey,
  })
  if (ok) {
    dealClosePreview.value = null
    if (targetStage.semantics === 'open') {
      showNextActivityPrompt.value = true
    } else {
      showNextActivityPrompt.value = false
    }
    void loadDealTimeline(payload.dealId)
  }
}

async function onPanelCreateNextActivity(payload: {
  dealId: string
  activityType: 'call' | 'meeting' | 'email'
  subject: string
  startsAt: string
  endsAt: string
  idempotencyKey: string
}): Promise<void> {
  const signal = scopeController.signal
  nextActivityBusy.value = true
  nextActivityError.value = null
  nextActivityValidationDetails.value = []
  try {
    await api.value.createActivity(
      {
        activity_type: payload.activityType,
        status: 'planned',
        direction: 'out',
        subject: payload.subject,
        scheduled_at: payload.startsAt || null,
        due_at: payload.endsAt || null,
        targets: [{ entity_type: 'deal', entity_id: payload.dealId, is_primary: true }],
      },
      payload.idempotencyKey,
      signal,
    )
    if (signal.aborted) return
    nextActivityForbidden.value = false
    nextActivitySuccessSeq.value++
    showNextActivityPrompt.value = false
    notice.value = { type: 'success', text: `Дело «${payload.subject}» создано.` }
    void loadDealTimeline(payload.dealId)
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      nextActivityForbidden.value = true
      return
    }
    if (isSalesUnprocessable(err)) {
      nextActivityValidationDetails.value = extractSalesValidationDetails(err)
    }
    nextActivityError.value = getSalesErrorMessage(err, 'Не удалось создать следующее дело.')
  } finally {
    if (!signal.aborted) nextActivityBusy.value = false
  }
}

function onPanelRequestNextActivity(kind: 'call' | 'meeting' | 'email'): void {
  nextActivityInitialType.value = kind
  nextActivityError.value = null
  nextActivityForbidden.value = false
  nextActivityValidationDetails.value = []
  showNextActivityPrompt.value = true
}

async function onPanelCompleteActivity(payload: {
  activityId: string
  idempotencyKey: string
}): Promise<void> {
  if (!selectedDealId.value) return
  const dealId = selectedDealId.value
  const signal = scopeController.signal
  completingActivityId.value = payload.activityId
  dealTimelineError.value = null
  try {
    await api.value.updateActivity(
      payload.activityId,
      { status: 'done' },
      payload.idempotencyKey,
      null,
      signal,
    )
    if (signal.aborted) return
    notice.value = { type: 'success', text: 'Дело отмечено выполненным.' }
    await loadDealTimeline(dealId)
    if (dealClosePreview.value && dealClosePreview.value.dealId === dealId && selectedDeal.value) {
      void onPanelPreviewClose({
        dealId,
        targetStageId: dealClosePreview.value.targetStageId,
        expectedVersion: selectedDeal.value.version,
      })
    }
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      dealTimelineForbidden.value = true
      dealTimeline.value = []
      dealTimelineCursor.value = null
      return
    }
    dealTimelineError.value = getSalesErrorMessage(err, 'Не удалось завершить дело.')
  } finally {
    if (!signal.aborted) completingActivityId.value = null
  }
}

async function onPanelCreateNote(payload: { body: string; idempotencyKey: string }): Promise<void> {
  if (!selectedDealId.value) return
  const dealId = selectedDealId.value
  const signal = scopeController.signal
  noteBusy.value = true
  noteError.value = null
  try {
    await api.value.addTimelineNote(
      {
        entity_type: 'deal',
        entity_id: dealId,
        body: payload.body,
      },
      payload.idempotencyKey,
      signal,
    )
    if (signal.aborted) return
    noteSuccessSeq.value++
    notice.value = { type: 'success', text: 'Заметка сохранена в хронологии.' }
    void loadDealTimeline(dealId)
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      dealTimelineForbidden.value = true
      dealTimeline.value = []
      dealTimelineCursor.value = null
      return
    }
    noteError.value = getSalesErrorMessage(err, 'Не удалось сохранить заметку.')
  } finally {
    if (!signal.aborted) noteBusy.value = false
  }
}

function onPanelTimelineFilterChange(payload: { actionable: boolean | null; source: string | null }): void {
  dealTimelineActionable.value = payload.actionable
  dealTimelineSource.value = payload.source
  if (selectedDealId.value) void loadDealTimeline(selectedDealId.value)
}

function onPanelTimelineLoadMore(): void {
  if (selectedDealId.value) void loadDealTimeline(selectedDealId.value, { append: true })
}

async function onPanelSaveFields(payload: {
  dealId: string
  version: number
  fields: Record<string, unknown>
  idempotencyKey: string
}): Promise<void> {
  const signal = scopeController.signal
  dealPanelBusy.value = true
  dealPanelError.value = null
  dealPanelErrorStatus.value = null
  dealPanelValidationDetails.value = []
  try {
    const updated = await api.value.updateDeal(
      payload.dealId,
      {
        version: payload.version,
        ...(payload.fields as { title?: string; amount_minor?: string }),
      },
      payload.idempotencyKey,
      signal,
    )
    if (signal.aborted) return
    deals.value = deals.value.map((d) => (d.id === payload.dealId ? { ...d, ...updated } : d))
    if (selectedDeal.value?.id === payload.dealId) {
      const merged = deals.value.find((d) => d.id === payload.dealId)
      if (merged) selectedDeal.value = toDealRecord(merged)
    }
    notice.value = { type: 'success', text: 'Поля сделки сохранены.' }
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      dealPanelForbidden.value = true
      dealsCapabilities.value = { ...dealsCapabilities.value, can_edit_deal: false }
      selectedDeal.value = null
      dealClosePreview.value = null
      dealTimeline.value = []
      dealTimelineCursor.value = null
      notice.value = { type: 'error', text: 'Недостаточно прав для редактирования сделки (403).' }
      return
    }
    if (isSalesConflict(err)) {
      dealPanelErrorStatus.value = 409
      dealPanelError.value = 'Конфликт версии (409). Обновите сделку — введённые поля сохранены.'
      return
    }
    if (isSalesUnprocessable(err)) {
      dealPanelErrorStatus.value = 422
      dealPanelValidationDetails.value = extractSalesValidationDetails(err)
    }
    dealPanelError.value = getSalesErrorMessage(err, 'Не удалось сохранить поля сделки.')
  } finally {
    if (!signal.aborted) dealPanelBusy.value = false
  }
}

async function loadSavedViews(): Promise<void> {
  const seq = ++savedViewsSeq
  const signal = scopeController.signal
  const entityType = currentTabMeta.value.entityType
  savedViewsLoading.value = true
  try {
    const items = await api.value.listSavedViews(entityType, signal)
    if (seq !== savedViewsSeq || signal.aborted) return
    savedViews.value = items
  } catch (err) {
    if (seq !== savedViewsSeq || signal.aborted || isSalesAbortError(err)) return
    savedViews.value = []
  } finally {
    if (seq === savedViewsSeq) savedViewsLoading.value = false
  }
}

async function executeView(viewId: string): Promise<void> {
  const seq = ++viewRequestSeq
  const signal = scopeController.signal
  savedViewFlsError.value = null
  savedViewError.value = null
  savedViewMaskedFields.value = []
  tabForbidden.value = null
  loading.value = true
  try {
    const result = await api.value.executeSavedView(viewId, signal)
    if (seq !== viewRequestSeq || signal.aborted) return
    savedViewRows.value = result.rows
    savedViewMaskedFields.value = Array.isArray(result._fls_masked_fields)
      ? result._fls_masked_fields
      : []
  } catch (err) {
    if (seq !== viewRequestSeq || signal.aborted || isSalesAbortError(err)) return
    savedViewRows.value = []
    if (isSalesForbidden(err)) {
      savedViewFlsError.value =
        'Одно или несколько полей сохранённого представления больше недоступны вашей роли (FLS 403). Сбросьте представление, чтобы вернуться к стандартному списку.'
    } else {
      const msg = getSalesErrorMessage(err, 'Не удалось выполнить сохранённое представление.')
      savedViewError.value = msg
      notice.value = {
        type: 'error',
        text: msg,
        retry: () => {
          void executeView(viewId)
        },
      }
    }
  } finally {
    if (seq === viewRequestSeq) loading.value = false
  }
}

async function selectTab(tab: SalesTab): Promise<void> {
  if (activeTab.value === tab) return
  activeTab.value = tab
  activeViewId.value = null
  savedViewRows.value = null
  savedViewMaskedFields.value = []
  savedViewFlsError.value = null
  savedViewError.value = null
  tabForbidden.value = null
  loadError.value = null
  notice.value = null
  sheetOpen.value = false
  sheetSource.value = null
  if (tab !== 'deals') {
    selectedDeal.value = null
    pendingTransition.value = null
    createDealOpen.value = false
    pipelineSettingsOpen.value = false
  }
  await syncQuery(tab, null, tab === 'deals' ? { dealView: activeDealView.value } : undefined)
  const jobs: Promise<unknown>[] = [loadTabData(), loadSavedViews()]
  if (tab === 'deals') jobs.push(loadDealsMeta())
  await Promise.all(jobs)
}

async function onSelectSavedView(viewId: string | null): Promise<void> {
  activeViewId.value = viewId
  savedViewFlsError.value = null
  savedViewError.value = null
  savedViewMaskedFields.value = []
  await syncQuery(activeTab.value, viewId)
  if (!viewId) {
    savedViewRows.value = null
    await loadTabData()
    return
  }
  await executeView(viewId)
}

async function clearSavedView(): Promise<void> {
  await onSelectSavedView(null)
}

async function handleSaveView(title: string): Promise<void> {
  const signal = scopeController.signal
  saveViewBusy.value = true
  saveViewError.value = undefined
  try {
    const created = await api.value.createSavedView(
      {
        title,
        entityType: currentTabMeta.value.entityType,
        viewType: 'list',
        visibility: 'private',
        filterAstJson: JSON.stringify({ op: 'and', conditions: [] }),
        sortSpecJson: JSON.stringify([]),
        displayFields:
          activeTab.value === 'deals'
            ? ['id', 'title', 'stage_id', 'amount_minor', 'currency', 'status', 'version']
            : activeTab.value === 'requests'
              ? ['id', 'subject', 'status', 'version']
              : activeTab.value === 'conversations'
                ? ['id', 'channel_type', 'status', 'version']
                : ['id', 'title', 'status', 'version'],
        creatorTimezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
      },
      newSalesIdempotencyKey(),
      signal,
    )
    if (signal.aborted) return
    savedViews.value = [created, ...savedViews.value.filter((v) => v.id !== created.id)]
    activeViewId.value = created.id
    saveViewModalOpen.value = false
    await syncQuery(activeTab.value, created.id)
    notice.value = { type: 'success', text: `Представление «${created.title}» сохранено.` }
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    saveViewError.value = isSalesForbidden(err)
      ? 'Недостаточно прав для сохранения представления (403).'
      : getSalesErrorMessage(err, 'Не удалось сохранить представление.')
  } finally {
    if (!signal.aborted) saveViewBusy.value = false
  }
}

async function changeLeadMode(mode: LeadMode): Promise<void> {
  if (!canManageLeadMode.value || leadModeBusy.value || mode === effectiveLeadMode.value) return
  const signal = scopeController.signal
  leadModeBusy.value = true
  notice.value = null
  try {
    const result = await api.value.setLeadMode(mode, newSalesIdempotencyKey(), signal)
    if (signal.aborted) return
    const resolvedMode: LeadMode =
      result.mode ?? (result.enabled ? 'enabled' : mode === 'batch_convert_to_deals' ? 'batch_convert_to_deals' : 'graceful_drain')
    meta.value = {
      ...meta.value,
      lead_mode: resolvedMode,
      lead_mode_enabled: result.enabled,
      open_legacy_leads_count: result.open_legacy_leads_count,
    }
    notice.value = {
      type: 'success',
      text: result.enabled
        ? 'Включён классический режим с лидами.'
        : `Режим изменён на ${resolvedMode}. Открытых лидов: ${result.open_legacy_leads_count}.`,
    }
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      meta.value = { ...meta.value, can_manage_lead_mode: false }
      notice.value = { type: 'error', text: 'Недостаточно прав для смены режима лидов (403).' }
      return
    }
    notice.value = {
      type: 'error',
      text: getSalesErrorMessage(err, 'Не удалось переключить режим лидов.'),
      retry: isSalesNetworkError(err) || !isSalesUnprocessable(err) ? () => { void changeLeadMode(mode) } : undefined,
    }
  } finally {
    if (!signal.aborted) leadModeBusy.value = false
  }
}

async function claimNext(): Promise<void> {
  if (claimingNext.value || tabForbidden.value) return
  const signal = scopeController.signal
  claimingNext.value = true
  notice.value = null
  try {
    const claimed = await api.value.claimNextConversation(newSalesIdempotencyKey(), null, signal)
    if (signal.aborted) return
    if (!claimed) {
      notice.value = { type: 'info', text: 'Очередь входящих пуста.' }
      return
    }
    conversations.value = conversations.value.some((c) => c.id === claimed.id)
      ? conversations.value.map((c) => (c.id === claimed.id ? { ...c, ...claimed } : c))
      : [claimed, ...conversations.value]
    notice.value = { type: 'success', text: `Диалог ${claimed.id.slice(0, 8)} взят в работу.` }
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      conversations.value = []
      tabForbidden.value = forbiddenCopyForTab('conversations')
      return
    }
    notice.value = {
      type: 'error',
      text: getSalesErrorMessage(err, 'Не удалось взять следующий диалог из очереди.'),
      retry: () => { void claimNext() },
    }
  } finally {
    if (!signal.aborted) claimingNext.value = false
  }
}

async function claimRow(row: SalesConversationRow): Promise<void> {
  if (claimingId.value || tabForbidden.value) return
  const signal = scopeController.signal
  claimingId.value = row.id
  notice.value = null
  try {
    const claimed = await api.value.claimConversation(
      row.id,
      row.version,
      newSalesIdempotencyKey(),
      null,
      signal,
    )
    if (signal.aborted) return
    if (claimed) {
      conversations.value = conversations.value.map((c) =>
        c.id === row.id ? { ...c, ...claimed } : c,
      )
      notice.value = { type: 'success', text: `Диалог ${row.id.slice(0, 8)} назначен вам.` }
    }
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      notice.value = { type: 'error', text: 'Нет доступа к назначению этого диалога (403).' }
      return
    }
    if (isSalesConflict(err)) {
      notice.value = {
        type: 'warning',
        text: 'Диалог уже изменился или взят другим оператором. Список обновлён.',
      }
      await loadTabData()
    } else {
      notice.value = {
        type: 'error',
        text: getSalesErrorMessage(err, 'Не удалось взять диалог в работу.'),
        retry: isSalesNetworkError(err) ? () => { void claimRow(row) } : undefined,
      }
    }
  } finally {
    if (!signal.aborted) claimingId.value = null
  }
}

function openRequestQualification(row: SalesRequestRow, event: Event): void {
  sheetTriggerEl = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  sheetSource.value = {
    entity: 'request',
    id: row.id,
    title: row.subject,
    version: row.version,
    status: row.status,
    pipelineId: row.pipeline_id ?? null,
    description: row.description ?? null,
    intakeChannel: row.intake_channel ?? null,
    requesterName: row.requester_name ?? null,
    requesterCompanyName: row.requester_company_name ?? null,
    estimatedAmountMinor: row.estimated_amount_minor ?? null,
    currency: row.currency ?? null,
    ownerId: row.owner_id ?? null,
    createdAt: row.created_at ?? null,
    convertedDealId: row.converted_deal_id ?? null,
    convertedLeadId: row.converted_lead_id ?? null,
    sourceRef: row.sourceRef ?? null,
    conversationRestricted: row.sourceRef === null && Boolean(row.conversation_id),
  }
  sheetOpen.value = true
}

function openLeadQualification(row: SalesLeadRow, event: Event): void {
  sheetTriggerEl = event.currentTarget instanceof HTMLElement ? event.currentTarget : null
  sheetSource.value = {
    entity: 'lead',
    id: row.id,
    title: row.title,
    version: row.version,
    status: row.status,
    pipelineId: row.pipeline_id ?? null,
    contactId: row.contact_id ?? null,
    companyId: row.crm_company_id ?? null,
    estimatedAmountMinor: row.estimated_amount_minor ?? null,
    currency: row.currency ?? null,
    ownerId: row.owner_id ?? null,
    createdAt: row.created_at ?? null,
    convertedDealId: row.converted_deal_id ?? null,
  }
  sheetOpen.value = true
}

async function navigateToResult(entityType: 'deal' | 'lead', entityId: string): Promise<void> {
  sheetOpen.value = false
  if (entityType === 'lead') {
    activeTab.value = 'leads'
    activeViewId.value = null
    savedViewRows.value = null
    savedViewMaskedFields.value = []
    savedViewFlsError.value = null
    await router.replace({
      query: { ...route.query, tab: 'leads', viewId: undefined },
      hash: route.hash,
    })
    await Promise.all([loadTabData(), loadSavedViews()])
    return
  }
  await router.replace({
    query: { ...route.query, deal: entityId },
    hash: route.hash,
  })
}

async function onConverted(outcome: QualificationOutcome): Promise<void> {
  notice.value = {
    type: 'success',
    text:
      outcome.entity_type === 'deal'
        ? `Сделка ${outcome.entity_id} успешно создана.`
        : `Лид ${outcome.entity_id} успешно создан.`,
  }
  await loadTabData()
}

async function onOpenExisting(outcome: QualificationOutcome): Promise<void> {
  await navigateToResult(outcome.entity_type, outcome.entity_id)
}

async function onSheetAfterLeave(): Promise<void> {
  await nextTick()
  if (sheetTriggerEl?.isConnected) {
    sheetTriggerEl.focus({ preventScroll: true })
  }
  sheetTriggerEl = null
}

watch(
  () => JSON.stringify(session.queryScope),
  async () => {
    resetScopeState()
    const jobs: Promise<unknown>[] = [loadTabData(), loadSavedViews()]
    if (activeTab.value === 'deals') jobs.push(loadDealsMeta())
    await Promise.all(jobs)
    if (activeViewId.value) {
      await executeView(activeViewId.value)
    }
  },
)

watch(
  () => [route.query.tab, route.query.view, route.query.viewId, route.query.deal] as const,
  async ([nextTabRaw, nextDealViewRaw, nextViewRaw, nextDealRaw]) => {
    const nextTab = parseTab(nextTabRaw, nextDealViewRaw)
    const nextDealView = parseDealView(nextDealViewRaw)
    const nextView = typeof nextViewRaw === 'string' && nextViewRaw ? nextViewRaw : null
    const nextDealId = typeof nextDealRaw === 'string' && nextDealRaw ? nextDealRaw : null
    selectedDealId.value = nextDealId
    if (!nextDealId) selectedDeal.value = null
    const dealViewChanged = nextDealView !== activeDealView.value
    activeDealView.value = nextDealView
    if (nextTab === activeTab.value && nextView === activeViewId.value) {
      if (nextDealId && nextTab === 'deals' && !selectedDeal.value) {
        const match = deals.value.find((d) => d.id === nextDealId)
        if (match) selectedDeal.value = toDealRecord(match)
        else void refreshDealDetail(nextDealId)
        void loadDealTimeline(nextDealId)
      }
      if (!dealViewChanged) return
      return
    }
    const tabChanged = nextTab !== activeTab.value
    activeTab.value = nextTab
    activeViewId.value = nextView
    savedViewRows.value = null
    savedViewMaskedFields.value = []
    savedViewFlsError.value = null
    savedViewError.value = null
    if (tabChanged) {
      tabForbidden.value = null
      loadError.value = null
      notice.value = null
      sheetOpen.value = false
      sheetSource.value = null
      await loadSavedViews()
      if (nextTab === 'deals') await loadDealsMeta()
    }
    if (nextView) await executeView(nextView)
    else await loadTabData()
  },
)

onMounted(async () => {
  await syncQuery(activeTab.value, activeViewId.value, {
    dealView: activeTab.value === 'deals' ? activeDealView.value : undefined,
    omitTabWhenDeals: !route.query.tab,
  })
  const jobs: Promise<unknown>[] = [loadTabData(), loadSavedViews()]
  if (activeTab.value === 'deals') jobs.push(loadDealsMeta())
  await Promise.all(jobs)
  if (activeViewId.value) {
    await executeView(activeViewId.value)
  }
})

onBeforeUnmount(() => {
  scopeController.abort()
})
</script>

<template>
  <div class="fx-sales-screen" data-sales-screen>
    <FxPageHeader
      title="Продажи и квалификация"
      description="Единый рабочий экран для обращений, входящих диалогов и лидов."
    >
      <template #actions>
        <FxTag
          size="small"
          :type="effectiveLeadMode === 'enabled' ? 'info' : 'success'"
          data-lead-mode-badge
        >
          {{ leadModeBadgeLabel }}
        </FxTag>
        <FxButton
          v-if="activeTab === 'deals' && canCreateDeals"
          type="primary"
          data-create-deal-btn
          @click="openCreateDealSheet"
        >
          Создать сделку
        </FxButton>
        <FxButton
          v-if="activeTab === 'conversations' && !tabForbidden"
          type="primary"
          :loading="claimingNext"
          data-claim-next
          @click="claimNext"
        >
          Взять следующее
        </FxButton>
      </template>

      <template #tabs>
        <div class="fx-sales-tabs" role="tablist" aria-label="Разделы квалификации">
          <button
            v-for="tab in TAB_ITEMS"
            :key="tab.id"
            type="button"
            role="tab"
            class="fx-sales-tab"
            :class="{ '--active': activeTab === tab.id }"
            :aria-selected="activeTab === tab.id"
            :data-sales-tab="tab.id"
            @click="selectTab(tab.id)"
          >
            <FxIcon :name="tab.icon" :size="16" />
            <span>{{ tab.label }}</span>
          </button>
        </div>
      </template>
    </FxPageHeader>

    <section
      v-if="activeTab === 'deals' && !tabForbidden"
      class="fx-deals-toolbar"
      aria-label="Фильтры и вид сделок"
      data-deals-toolbar
    >
      <div class="fx-deals-toolbar__filters">
        <div class="fx-deals-toolbar__pipeline">
          <FxSelect
            :value="selectedPipelineId"
            :options="pipelineOptions"
            clearable
            placeholder="Все воронки"
            data-pipeline-select
            @update:value="(val: string | null) => onPipelineChange(val)"
          />
        </div>
        <div class="fx-deals-toolbar__search">
          <FxInput
            v-model:value="dealSearchInput"
            placeholder="Поиск по названию сделки…"
            clearable
            data-deals-search
            @keydown.enter.prevent="applyDealSearch"
            @clear="applyDealSearch"
          />
        </div>
        <FxButton size="small" secondary data-deals-search-btn @click="applyDealSearch">
          Найти
        </FxButton>
        <div class="fx-deals-toolbar__status">
          <FxSelect
            :value="dealStatusFilter"
            :options="DEAL_STATUS_OPTIONS"
            clearable
            placeholder="Все статусы"
            data-deals-status-filter
            @update:value="(val: 'open' | 'won' | 'lost' | null) => onDealStatusChange(val)"
          />
        </div>
        <FxButton
          v-if="hasActiveDealFilters"
          size="small"
          secondary
          data-deals-reset-filters
          @click="resetDealFilters"
        >
          Сбросить фильтры
        </FxButton>
      </div>

      <div class="fx-deals-view-switch" role="group" aria-label="Вид сделок" data-deal-view-switcher>
        <FxButton
          size="small"
          :type="activeDealView === 'pipeline' ? 'primary' : 'default'"
          :secondary="activeDealView !== 'pipeline'"
          :aria-pressed="activeDealView === 'pipeline'"
          data-deal-view-switch="pipeline"
          @click="selectDealView('pipeline')"
        >
          Воронка
        </FxButton>
        <FxButton
          size="small"
          :type="activeDealView === 'list' ? 'primary' : 'default'"
          :secondary="activeDealView !== 'list'"
          :aria-pressed="activeDealView === 'list'"
          data-deal-view-switch="list"
          @click="selectDealView('list')"
        >
          Список
        </FxButton>
        <FxButton
          size="small"
          secondary
          data-open-pipeline-settings
          @click="pipelineSettingsOpen = true"
        >
          Настройка
        </FxButton>
      </div>
    </section>

    <section
      v-if="canManageLeadMode && activeTab !== 'deals'"
      class="fx-sales-lead-mode"
      aria-label="Управление режимом лидов"
      data-lead-mode-panel
    >
      <div class="fx-sales-lead-mode__copy">
        <strong>Режим лидов</strong>
        <FxText depth="3">
          Открытых лидов в очереди: {{ meta.open_legacy_leads_count ?? 0 }}
        </FxText>
      </div>
      <FxFlex :size="8" align="center" wrap>
        <FxButton
          v-for="opt in LEAD_MODE_OPTIONS"
          :key="opt.value"
          size="small"
          :type="effectiveLeadMode === opt.value ? 'primary' : 'default'"
          :secondary="effectiveLeadMode !== opt.value"
          :loading="leadModeBusy"
          :data-lead-mode-option="opt.value"
          @click="changeLeadMode(opt.value)"
        >
          {{ opt.label }}
        </FxButton>
      </FxFlex>
    </section>

    <section
      class="fx-sales-views"
      aria-label="Сохранённые представления"
      data-saved-views-bar
    >
      <div class="fx-sales-views__picker">
        <FxSelect
          :value="activeViewId"
          :options="savedViewOptions"
          :loading="savedViewsLoading"
          clearable
          placeholder="Стандартный список (выбрать представление…)"
          data-saved-view-select
          @update:value="(val: string | null) => onSelectSavedView(val)"
        />
      </div>
      <FxFlex :size="8" align="center" wrap>
        <FxTag size="small" :bordered="false" data-saved-view-scope>
          Вид для «{{ currentTabMeta.label }}»
        </FxTag>
        <FxButton
          v-if="activeViewId && savedViewError"
          size="small"
          secondary
          data-saved-view-retry
          @click="executeView(activeViewId)"
        >
          Повторить вид
        </FxButton>
        <FxButton
          v-if="activeViewId"
          size="small"
          secondary
          data-saved-view-clear
          @click="clearSavedView"
        >
          Сбросить вид
        </FxButton>
        <FxButton
          size="small"
          secondary
          type="primary"
          data-saved-view-save
          @click="saveViewModalOpen = true"
        >
          Сохранить вид
        </FxButton>
      </FxFlex>
    </section>

    <FxAlert
      v-if="savedViewFlsError"
      type="warning"
      data-saved-view-fls-alert
    >
      <div class="fx-sales-alert-row">
        <span>{{ savedViewFlsError }}</span>
        <FxButton size="tiny" secondary @click="clearSavedView">Сбросить представление</FxButton>
      </div>
    </FxAlert>

    <FxAlert v-if="savedViewMaskedFields.length > 0" type="info" data-fls-masked-notice>
      Скрыты поля по политике доступа (FLS): {{ savedViewMaskedFields.join(', ') }}
    </FxAlert>

    <FxAlert v-if="notice" :type="notice.type" data-sales-notice>
      <div class="fx-sales-alert-row">
        <span>{{ notice.text }}</span>
        <FxButton
          v-if="notice.retry"
          size="tiny"
          secondary
          data-sales-notice-retry
          @click="notice.retry()"
        >
          Повторить
        </FxButton>
      </div>
    </FxAlert>

    <FxAlert
      v-if="tabForbidden"
      type="error"
      :data-sales-forbidden="activeTab"
      :data-deals-forbidden="activeTab === 'deals' ? 'true' : undefined"
    >
      {{ tabForbidden }}
    </FxAlert>

    <FxSurface :state="surfaceState" :label="activeTab === 'deals' ? 'Сделки' : 'Список квалификации'" @retry="loadTabData">
      <template #empty>
        <FxEmptyState
          :icon="activeTab === 'deals' ? 'kanban' : 'list'"
          :title="activeTab === 'deals' ? 'Сделки не найдены' : 'Записей пока нет'"
          :description="activeTab === 'deals' ? 'Измените фильтры или создайте первую сделку.' : 'Новые обращения, входящие диалоги и лиды появятся здесь.'"
        />
      </template>

      <div v-if="!tabForbidden && !savedViewFlsError && activeTab === 'deals'" class="fx-deals-view-container">
        <FxAlert v-if="dealsAmountRedacted" type="info" data-deals-amount-redacted>
          Суммы сделок скрыты политикой доступа (FLS).
        </FxAlert>

        <DealPipeline
          v-if="activeDealView === 'pipeline'"
          :deals="visibleDeals"
          :stages="dealStages"
          :amount-redacted="dealsAmountRedacted"
          :can-move-stage="canMoveDealStages"
          :moving-deal-id="movingDealId"
          :selected-deal-id="selectedDealId"
          @move-deal="requestDealStageMove"
          @select-deal="openDeal"
        />

        <DealList
          v-else
          :deals="visibleDeals"
          :stages="dealStages"
          :sort="dealSort"
          :dir="dealDir"
          :amount-redacted="dealsAmountRedacted"
          :can-move-stage="canMoveDealStages"
          :moving-deal-id="movingDealId"
          :selected-deal-id="selectedDealId"
          @sort="onDealSort"
          @move-deal="requestDealStageMove"
          @select-deal="openDeal"
        />

        <DealPanel
          v-if="selectedDeal || dealPanelForbidden"
          :deal="selectedDeal"
          :stages="dealPanelStages"
          :lost-reasons="lostReasons"
          :can-move-stage="canMoveDealStages"
          :can-edit-deal="dealsCapabilities.can_edit_deal !== false"
          :amount-redacted="dealsAmountRedacted"
          :forbidden="dealPanelForbidden"
          :timeline="dealTimeline"
          :timeline-has-more="Boolean(dealTimelineCursor)"
          :timeline-loading="dealTimelineLoading"
          :timeline-error="dealTimelineError"
          :timeline-forbidden="dealTimelineForbidden"
          :can-complete-activity="dealsCapabilities.can_edit_deal !== false"
          :completing-activity-id="completingActivityId"
          :can-add-timeline-note="dealsCapabilities.can_edit_deal !== false"
          :note-busy="noteBusy"
          :note-error="noteError"
          :note-success-seq="noteSuccessSeq"
          :close-preview="dealClosePreview"
          :close-preview-error="dealClosePreviewError"
          :close-preview-forbidden="dealClosePreviewForbidden"
          :show-next-activity-prompt="showNextActivityPrompt"
          :next-activity-busy="nextActivityBusy"
          :next-activity-error="nextActivityError"
          :next-activity-forbidden="nextActivityForbidden"
          :next-activity-validation-details="nextActivityValidationDetails"
          :next-activity-initial-type="nextActivityInitialType"
          :next-activity-success-seq="nextActivitySuccessSeq"
          :busy="dealPanelBusy || (selectedDeal ? movingDealId === selectedDeal.id : false)"
          :error="dealPanelError"
          :error-status="dealPanelErrorStatus"
          :validation-details="dealPanelValidationDetails"
          @close="closeDealPanel"
          @move-stage="onPanelMoveStage"
          @preview-close="onPanelPreviewClose"
          @dismiss-close-preview="dealClosePreview = null"
          @create-next-activity="onPanelCreateNextActivity"
          @dismiss-next-activity="showNextActivityPrompt = false"
          @request-next-activity="onPanelRequestNextActivity"
          @timeline-filter-change="onPanelTimelineFilterChange"
          @timeline-load-more="onPanelTimelineLoadMore"
          @timeline-retry="selectedDealId && loadDealTimeline(selectedDealId)"
          @complete-activity="onPanelCompleteActivity"
          @create-note="onPanelCreateNote"
          @save-fields="onPanelSaveFields"
          @refresh="refreshDealDetail"
        />
      </div>

      <div v-else-if="!tabForbidden && !savedViewFlsError && activeTab === 'requests'" class="fx-sales-table-wrap">
        <FxTable :bordered="false" :single-line="false" data-requests-table>
          <thead>
            <tr>
              <th>Тема обращения</th>
              <th>Канал</th>
              <th>Клиент</th>
              <th>Ожидание</th>
              <th>Ответственный</th>
              <th>Оценка</th>
              <th>Статус</th>
              <th>Действия</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="row in visibleRequests"
              :key="row.id"
              :data-request-row="row.id"
            >
              <td>
                <strong>{{ row.subject }}</strong>
                <div class="fx-sales-sub">v{{ row.version }}</div>
              </td>
              <td>{{ row.intake_channel || '—' }}</td>
              <td>
                <div>{{ row.requester_name || '—' }}</div>
                <div v-if="row.requester_company_name" class="fx-sales-sub">
                  {{ row.requester_company_name }}
                </div>
              </td>
              <td>{{ formatWaitTime(row.created_at) }}</td>
              <td>{{ row.owner_id ? row.owner_id.slice(0, 8) : 'Не назначен' }}</td>
              <td>{{ formatMinorAmount(row.estimated_amount_minor, row.currency) }}</td>
              <td>
                <FxTag size="small" :type="row.status === 'converted' ? 'success' : 'default'">
                  {{ row.status }}
                </FxTag>
              </td>
              <td>
                <FxFlex :size="6" align="center" wrap>
                  <FxButton
                    v-if="row.status === 'converted' && (row.converted_deal_id || row.converted_lead_id)"
                    size="small"
                    secondary
                    type="success"
                    :data-open-converted-request="row.id"
                    @click="navigateToResult(row.converted_deal_id ? 'deal' : 'lead', (row.converted_deal_id || row.converted_lead_id)!)"
                  >
                    {{ row.converted_deal_id ? 'К сделке' : 'К лиду' }}
                  </FxButton>
                  <FxButton
                    v-else
                    size="small"
                    type="primary"
                    secondary
                    :disabled="row.status === 'converted'"
                    :data-qualify-request="row.id"
                    @click="openRequestQualification(row, $event)"
                  >
                    {{ effectiveLeadMode === 'enabled' ? 'В лид' : 'В сделку' }}
                  </FxButton>
                </FxFlex>
              </td>
            </tr>
          </tbody>
        </FxTable>
      </div>

      <div
        v-else-if="!tabForbidden && !savedViewFlsError && activeTab === 'conversations'"
        class="fx-sales-table-wrap"
      >
        <FxTable :bordered="false" :single-line="false" data-conversations-table>
          <thead>
            <tr>
              <th>Диалог</th>
              <th>Канал</th>
              <th>Статус</th>
              <th>Ожидание</th>
              <th>Непрочитано</th>
              <th>Оператор</th>
              <th>Действия</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="conv in visibleConversations"
              :key="conv.id"
              :data-conversation-row="conv.id"
            >
              <td>
                <strong>#{{ conv.id.slice(0, 8) }}</strong>
                <div
                  v-if="isConversationRestricted(conv)"
                  class="fx-sales-sub fx-sales-restricted"
                  data-conversation-restricted-row
                >
                  Содержимое скрыто (нет доступа)
                </div>
                <div v-else-if="conv.last_message_preview" class="fx-sales-sub" data-conversation-preview>
                  {{ conv.last_message_preview }}
                </div>
                <div class="fx-sales-sub">v{{ conv.version }}</div>
              </td>
              <td>{{ conv.channel_type || '—' }}</td>
              <td>
                <FxTag size="small" :type="conv.assigned_user_id ? 'success' : 'warning'">
                  {{ conv.status }}
                </FxTag>
              </td>
              <td>{{ formatWaitTime(conv.last_message_at ?? conv.created_at) }}</td>
              <td>{{ isConversationRestricted(conv) ? '—' : (conv.unread_count ?? 0) }}</td>
              <td>{{ conv.assigned_user_id || 'В очереди' }}</td>
              <td>
                <FxFlex :size="8" align="center" wrap>
                  <FxButton
                    v-if="!isConversationRestricted(conv)"
                    size="small"
                    secondary
                    type="primary"
                    :loading="claimingId === conv.id"
                    :data-claim-conversation="conv.id"
                    @click="claimRow(conv)"
                  >
                    Взять в работу
                  </FxButton>
                  <NuxtLink
                    v-if="!isConversationRestricted(conv) && conv.chatom_channel_id"
                    :to="`/messenger/${encodeURIComponent(conv.chatom_channel_id)}`"
                    class="fx-sales-messenger-link"
                    :data-messenger-link="conv.id"
                  >
                    <FxIcon name="open" :size="14" />
                    <span>Открыть в Messenger</span>
                  </NuxtLink>
                  <FxText v-if="isConversationRestricted(conv)" depth="3">Нет доступа</FxText>
                </FxFlex>
              </td>
            </tr>
          </tbody>
        </FxTable>
      </div>

      <div
        v-else-if="!tabForbidden && !savedViewFlsError && activeTab === 'leads'"
        class="fx-sales-table-wrap"
      >
        <FxTable :bordered="false" :single-line="false" data-leads-table>
          <thead>
            <tr>
              <th>Лид</th>
              <th>Ожидание</th>
              <th>Ответственный</th>
              <th>Оценка</th>
              <th>Статус</th>
              <th>Действия</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="lead in visibleLeads"
              :key="lead.id"
              :data-lead-row="lead.id"
            >
              <td>
                <strong>{{ lead.title }}</strong>
                <div class="fx-sales-sub">v{{ lead.version }}</div>
              </td>
              <td>{{ formatWaitTime(lead.created_at) }}</td>
              <td>{{ lead.owner_id ? lead.owner_id.slice(0, 8) : 'Не назначен' }}</td>
              <td>{{ formatMinorAmount(lead.estimated_amount_minor, lead.currency) }}</td>
              <td>
                <FxTag size="small" :type="lead.status === 'converted' ? 'success' : 'info'">
                  {{ lead.status }}
                </FxTag>
              </td>
              <td>
                <FxButton
                  v-if="lead.status === 'converted' && lead.converted_deal_id"
                  size="small"
                  secondary
                  type="success"
                  :data-open-converted-lead="lead.id"
                  @click="navigateToResult('deal', lead.converted_deal_id)"
                >
                  К сделке
                </FxButton>
                <FxButton
                  v-else
                  size="small"
                  type="primary"
                  secondary
                  :disabled="lead.status === 'converted'"
                  :data-qualify-lead="lead.id"
                  @click="openLeadQualification(lead, $event)"
                >
                  В сделку
                </FxButton>
              </td>
            </tr>
          </tbody>
        </FxTable>
      </div>
    </FxSurface>

    <QualificationSheet
      :show="sheetOpen"
      :source="sheetSource"
      :lead-mode="effectiveLeadMode"
      :api="api"
      @close="sheetOpen = false"
      @after-leave="onSheetAfterLeave"
      @converted="onConverted"
      @open-existing="onOpenExisting"
      @refresh="loadTabData"
    />

    <FxSheet
      :show="Boolean(pendingTransition)"
      :title="pendingTransition ? `Перевод в «${pendingTransition.targetStage.name}»` : 'Перевод сделки'"
      :busy="transitionBusy"
      @close="closePendingTransition"
    >
      <form
        v-if="pendingTransition"
        class="fx-sales-sheet-form"
        data-deal-transition-modal
        @submit.prevent="submitPendingTransition"
      >
        <FxText depth="3">
          Для перевода сделки «{{ pendingTransition.deal.title }}» заполните обязательные поля.
        </FxText>

        <label v-if="pendingTransition.missingFields.includes('title')" class="fx-sales-field">
          <span>Название сделки</span>
          <FxInput v-model:value="transitionTitleInput" data-transition-title />
        </label>

        <label v-if="pendingTransition.missingFields.includes('amount_minor')" class="fx-sales-field">
          <span>Сумма ({{ pendingTransition.deal.currency || 'RUB' }})</span>
          <FxInput
            v-model:value="transitionAmountInput"
            placeholder="Например: 15000.00"
            data-transition-amount
          />
        </label>

        <label v-if="pendingTransition.needsLostReason" class="fx-sales-field">
          <span>Причина проигрыша</span>
          <FxSelect
            v-if="lostReasonOptions.length > 0"
            :value="transitionLostReasonId"
            :options="lostReasonOptions"
            placeholder="Выберите причину проигрыша"
            data-transition-lost-reason
            @update:value="(val: string | null) => { transitionLostReasonId = val }"
          />
          <FxInput
            v-else
            v-model:value="transitionLostReasonManual"
            placeholder="UUID причины проигрыша"
            data-transition-lost-reason-input
          />
        </label>

        <FxAlert v-if="transitionError" type="error" data-transition-error>
          {{ transitionError }}
        </FxAlert>

        <FxFlex :size="8" justify="end">
          <FxButton secondary :disabled="transitionBusy" @click="closePendingTransition">
            Отмена
          </FxButton>
          <FxButton
            type="primary"
            attr-type="submit"
            :loading="transitionBusy"
            data-transition-submit
          >
            Перевести сделку
          </FxButton>
        </FxFlex>
      </form>
    </FxSheet>

    <FxSheet
      :show="createDealOpen"
      title="Новая сделка"
      :busy="createDealBusy"
      @close="createDealOpen = false"
    >
      <form
        class="fx-sales-sheet-form"
        data-create-deal-sheet
        @submit.prevent="submitCreateDeal"
      >
        <label class="fx-sales-field">
          <span>Название сделки</span>
          <FxInput
            v-model:value="createDealTitle"
            placeholder="Например: Поставка серверов"
            data-create-deal-title
          />
        </label>

        <label v-if="pipelineOptions.length > 0" class="fx-sales-field">
          <span>Воронка</span>
          <FxSelect
            :value="createDealPipelineId"
            :options="pipelineOptions"
            placeholder="Воронка по умолчанию"
            data-create-deal-pipeline
            @update:value="(val: string | null) => { createDealPipelineId = val }"
          />
        </label>

        <label class="fx-sales-field">
          <span>Сумма</span>
          <FxInput
            v-model:value="createDealAmount"
            placeholder="Например: 25000.50"
            data-create-deal-amount
          />
        </label>

        <label class="fx-sales-field">
          <span>Валюта</span>
          <FxSelect
            :value="createDealCurrency"
            :options="DEAL_CURRENCY_OPTIONS"
            data-create-deal-currency
            @update:value="(val: string | null) => { createDealCurrency = val || 'RUB' }"
          />
        </label>

        <FxAlert v-if="createDealError" type="error" data-create-deal-error>
          {{ createDealError }}
        </FxAlert>

        <FxFlex :size="8" justify="end">
          <FxButton secondary :disabled="createDealBusy" @click="createDealOpen = false">
            Отмена
          </FxButton>
          <FxButton
            type="primary"
            attr-type="submit"
            :loading="createDealBusy"
            data-create-deal-submit
          >
            Создать
          </FxButton>
        </FxFlex>
      </form>
    </FxSheet>

    <FxNameModal
      :show="saveViewModalOpen"
      title="Сохранить представление"
      label="Название представления"
      placeholder="Например: Мои открытые обращения"
      :limit="200"
      :busy="saveViewBusy"
      :error="saveViewError"
      @close="saveViewModalOpen = false"
      @submit="handleSaveView"
    >
      Сохраняет текущую вкладку «{{ currentTabMeta.label }}» как личное представление.
    </FxNameModal>

    <FxSheet
      :show="pipelineSettingsOpen"
      title="Настройка воронки и представлений"
      :width="760"
      @close="pipelineSettingsOpen = false"
    >
      <PipelineSettings
        :stages="dealPanelStages"
        :lost-reasons="lostReasons"
        :saved-views="savedViews"
        :pipeline-id="selectedPipelineId ?? undefined"
        :entity-type="currentTabMeta.entityType"
        :active-view-id="activeViewId"
        :can-manage-pipeline="dealsCapabilities.can_manage_pipeline === true"
        :can-manage-shared-views="dealsCapabilities.can_manage_pipeline === true"
        :api="api"
        @close="pipelineSettingsOpen = false"
        @refresh="() => { void loadTabData(); void loadDealsMeta(); void loadSavedViews() }"
        @select-saved-view="(viewId: string | null) => { pipelineSettingsOpen = false; void onSelectSavedView(viewId) }"
      />
    </FxSheet>
  </div>
</template>

<style scoped lang="scss">
.fx-sales-screen {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.fx-sales-tabs {
  display: flex;
  gap: var(--spacing-xs);
  flex-wrap: wrap;
}

.fx-sales-tab {
  display: inline-flex;
  align-items: center;
  gap: var(--spacing-xs);
  padding: var(--spacing-xs) var(--spacing-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font: inherit;
  cursor: pointer;

  &.--active {
    border-color: var(--color-action-primary);
    background: var(--color-action-primary);
    color: var(--color-on-primary);
  }
}

.fx-deals-toolbar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--spacing-sm);
  padding: var(--spacing-sm) var(--spacing-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
}

.fx-deals-toolbar__filters {
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
  flex: 1 1 auto;
}

.fx-deals-toolbar__pipeline {
  min-width: 190px;
}

.fx-deals-toolbar__search {
  min-width: 210px;
  flex: 1 1 210px;
  max-width: 320px;
}

.fx-deals-toolbar__status {
  min-width: 150px;
}

.fx-deals-view-switch {
  display: inline-flex;
  gap: 6px;
}

.fx-deals-view-container {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.fx-sales-sheet-form {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.fx-sales-field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 13px;
}

.fx-sales-lead-mode {
  display: flex;
  justify-content: space-between;
  align-items: center;
  flex-wrap: wrap;
  gap: var(--spacing-sm);
  padding: var(--spacing-sm) var(--spacing-md);
  border: 1px solid var(--color-border-strong);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
}

.fx-sales-lead-mode__copy {
  display: flex;
  flex-direction: column;
  gap: 2px;
}

.fx-sales-views {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--spacing-sm);
}

.fx-sales-views__picker {
  flex: 1 1 280px;
  max-width: 420px;
}

.fx-sales-alert-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: var(--spacing-sm);
}

.fx-sales-table-wrap {
  overflow-x: auto;
}

.fx-sales-sub {
  font-size: 12px;
  color: var(--color-text-muted);
}

.fx-sales-restricted {
  font-style: italic;
}

.fx-sales-messenger-link {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  color: var(--color-link);
  text-decoration: none;
  font-size: 13px;

  &:hover {
    text-decoration: underline;
  }
}

@media (max-width: 768px) {
  .fx-sales-views {
    flex-direction: column;
    align-items: stretch;
  }

  .fx-sales-views__picker {
    flex: 1 1 auto;
    max-width: none;
  }

  .fx-sales-tab {
    flex: 1 1 auto;
    justify-content: center;
  }
}
</style>
