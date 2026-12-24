<script setup lang="ts">
import { computed, defineAsyncComponent, inject, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { workspaceExtensions } from '~/core/contracts/extensions'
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
  type DealRelation,
  type LeadMode,
  type QualificationOutcome,
  type QualificationSource,
  type SalesApi,
  type SalesConversationRow,
  type SalesDealCapabilities,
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
import SalesClientSheet from './SalesClientSheet.vue'
import QualificationSheet from './QualificationSheet.vue'

const extensions = inject(workspaceExtensions, null)
const TaskForm = computed(() => extensions?.TaskForm ?? null)
const TaskPanel = computed(() => extensions?.TaskPanel ?? null)
type ClientRef = { entityType: 'contact' | 'company'; id: string }

interface SalesNotice {
  type: 'success' | 'info' | 'warning' | 'error'
  text: string
  retry?: () => void
}

interface PendingDealTransition {
  deal: SalesDealRow
  targetStage: SalesDealStageSummary
  missingFields: string[]
}

const TAB_ITEMS: readonly { id: SalesTab; label: string; entityType: string; icon: string }[] = [
  { id: 'deals', label: 'Сделки', entityType: 'sales.deal', icon: 'kanban' },
  { id: 'requests', label: 'Обращения', entityType: 'sales.request', icon: 'list' },
  { id: 'conversations', label: 'Входящие', entityType: 'crm.conversation', icon: 'messages' },
  { id: 'leads', label: 'Лиды', entityType: 'sales.lead', icon: 'flag' },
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
    total_amount_minor: s.total_amount_minor,
  }
}

function toDealRecord(d: SalesDealRow): DealRecord {
  return {
    ...d,
    currency: d.currency ?? 'RUB',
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

const panel = ref<InstanceType<typeof DealPanel> | null>(null)
const activeClient = ref<ClientRef | null>(null)
const creatingTask = ref(false)
const openTaskId = ref<string | null>(null)
const openEntry = ref<DealTimelineEntry | null>(null)
let panelEpoch = 0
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
const linkedTasks = ref<DealTimelineEntry[]>([])
const timelineEntries = computed(() => {
  const entries = dealTimeline.value
  const linked = linkedTasks.value.filter(task => !entries.some(e => e.source_ref_id === task.source_ref_id))
  if (!linked.length) return entries
  return [...entries, ...linked].sort((a, b) => Date.parse(b.occurred_at) - Date.parse(a.occurred_at))
})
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
// Conversion links are not included in every Sales read projection. Keep only
// submitted IDs for this scope and resolve labels through authorized reads.
const convertedClients = new Map<string, Pick<QualificationOutcome, 'contactId' | 'companyId'>>()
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

const amountHidden = computed(() => dealsAmountRedacted.value || savedViewMaskedFields.value.includes('amount_minor'))

const viewQuery = computed(() => {
  const items = []
  if (selectedPipelineId.value) items.push({ field: 'pipeline_id', op: 'eq', value: selectedPipelineId.value })
  if (dealStatusFilter.value) items.push({ field: 'status', op: 'eq', value: dealStatusFilter.value })
  if (dealSearch.value) items.push({ field: 'title', op: 'contains', value: dealSearch.value })
  return {
    filterAstJson: JSON.stringify({ combinator: 'and', items }),
    sortSpecJson: JSON.stringify(dealSort.value === 'id' ? [] : [{ field: dealSort.value, direction: dealDir.value }]),
  }
})

const projectedFields = ref<string[]>([])
const viewColumns = computed(() => {
  if (!activeViewId.value || !savedViewRows.value) return undefined
  // The list endpoint only returns metadata. Execution projects the selected fields.
  return savedViews.value.find(v => v.id === activeViewId.value)?.displayFields ??
    projectedFields.value
})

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
  panelEpoch++
  linkedTasks.value = []
  dealDetailSeq++
  dealPanelBusy.value = false
  activeClient.value = null
  creatingTask.value = false
  openTaskId.value = null
  openEntry.value = null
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
  convertedClients.clear()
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

  activeViewId.value = null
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
  saveViewBusy.value = false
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
  if (tab === 'deals') {
    Object.assign(nextQuery, {
      pipeline: selectedPipelineId.value ?? undefined,
      status: dealStatusFilter.value ?? undefined,
      q: dealSearch.value || undefined,
      sort: dealSort.value === 'updated_at' && dealDir.value === 'desc' ? undefined : dealSort.value,
      dir: dealSort.value === 'updated_at' && dealDir.value === 'desc' ? undefined : dealDir.value,
    })
  }
  if (Object.keys(nextQuery).every(key => nextQuery[key] === route.query[key])) return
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
  viewRequestSeq++
  const signal = scopeController.signal
  loading.value = true
  loadError.value = null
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
      tabForbidden.value = null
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
    } else if (tab === 'requests') {
      const res = await api.value.listRequests(signal)
      if (seq !== tabRequestSeq || signal.aborted) return
      requests.value = res.data
      tabForbidden.value = null
      mergeMeta(res.meta)
    } else if (tab === 'conversations') {
      const res = await api.value.listConversations(signal)
      if (seq !== tabRequestSeq || signal.aborted) return
      conversations.value = res.data
      tabForbidden.value = null
      mergeMeta(res.meta)
    } else {
      const res = await api.value.listLeads(signal)
      if (seq !== tabRequestSeq || signal.aborted) return
      leads.value = res.data
      tabForbidden.value = null
      mergeMeta(res.meta)
    }
    if (activeViewId.value) await executeView(activeViewId.value)
    if (seq !== tabRequestSeq || signal.aborted || savedViewFlsError.value || savedViewError.value) return
    if (tab === 'deals' && selectedDealId.value) {
      const id = selectedDealId.value
      const match = visibleDeals.value.find(row => row.id === id)
      if (match) {
        dealPanelForbidden.value = false
        selectedDeal.value = toDealRecord(match)
      } else {
        void refreshDealDetail(id)
      }
      void loadDealTimeline(id)
    }
  } catch (err) {
    if (seq !== tabRequestSeq || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      // Fail closed: wipe any stale rows and close qualification drawer / deal panel for this forbidden tab.
      viewRequestSeq++
      clearDealSubState()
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

async function changeDealQuery(): Promise<void> {
  if (activeTab.value !== 'deals') return
  // Editing a filter or sort switches back to the standard query.
  const hadView = Boolean(activeViewId.value)
  const signal = scopeController.signal
  await syncQuery('deals', null, { omitTabWhenDeals: !route.query.tab })
  if (!hadView && !signal.aborted && activeTab.value === 'deals') await loadTabData()
}

function onPipelineChange(pipelineId: string | null) {
  selectedPipelineId.value = pipelineId || null
  void changeDealQuery()
}

function onDealStatusChange(status: 'open' | 'won' | 'lost' | null) {
  dealStatusFilter.value = status || null
  void changeDealQuery()
}

function applyDealSearch() {
  dealSearch.value = dealSearchInput.value.trim()
  void changeDealQuery()
}

function resetDealFilters() {
  selectedPipelineId.value = null
  dealSearchInput.value = ''
  dealSearch.value = ''
  dealStatusFilter.value = null
  void changeDealQuery()
}

function onDealSort(field: SalesDealSort) {
  if (dealSort.value === field) {
    dealDir.value = dealDir.value === 'asc' ? 'desc' : 'asc'
  } else {
    dealSort.value = field
    dealDir.value = field === 'title' ? 'asc' : 'desc'
  }
  void changeDealQuery()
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

async function requestDealStageMove(payload: {
  deal: SalesDealRow
  targetStageId: string
  method: 'drag' | 'keyboard' | 'menu'
}): Promise<void> {
  if (!canMoveDealStages.value || movingDealId.value) return
  const targetStage = dealStages.value.find((s) => s.id === payload.targetStageId)
  if (!targetStage || targetStage.id === payload.deal.stage_id) return
  if (targetStage.pipeline_id !== payload.deal.pipeline_id) {
    notice.value = { type: 'warning', text: 'Выберите стадию воронки этой сделки.' }
    return
  }
  if (amountHidden.value && targetStage.required_fields?.includes('amount_minor')) {
    notice.value = { type: 'warning', text: 'Для перехода нужна сумма, скрытая политикой доступа.' }
    return
  }
  if (targetStage.semantics !== 'open') {
    const signal = scopeController.signal
    await openDeal(payload.deal)
    await nextTick()
    if (!signal.aborted && selectedDealId.value === payload.deal.id) {
      panel.value?.onStageClick(toStageSummary(targetStage))
    }
    return
  }
  const missingFields = missingRequiredFields(payload.deal, targetStage)
  if (missingFields.some(field => !['title', 'amount_minor'].includes(field)) ||
      (missingFields.length && dealsCapabilities.value.can_edit_deal === false)) {
    notice.value = { type: 'warning', text: 'Обязательные поля стадии недоступны для изменения.' }
    return
  }
  if (missingFields.length > 0) {
    pendingTransition.value = { deal: payload.deal, targetStage, missingFields }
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

function updateDealRows(id: string, patch: Partial<SalesDealRow>) {
  deals.value = deals.value.map(row => row.id === id ? { ...row, ...patch } : row)
  if (savedViewRows.value) {
    savedViewRows.value = savedViewRows.value.map(row => row.id === id ? { ...row, ...patch } : row)
  }
  if (selectedDeal.value?.id === id) {
    selectedDeal.value = toDealRecord({ ...selectedDeal.value, ...patch })
  }
}

async function executeDealStageMove(
  deal: SalesDealRow,
  targetStage: SalesDealStageSummary,
  extra?: { lostReasonId?: string; patchFields?: Record<string, unknown>; idempotencyKey?: string },
): Promise<boolean> {
  if (movingDealId.value || !canMoveDealStages.value) return false
  if (amountHidden.value && (targetStage.required_fields?.includes('amount_minor') || extra?.patchFields?.amount_minor !== undefined)) return false
  if (targetStage.semantics !== 'open') {
    const preview = dealClosePreview.value
    if (!preview?.canClose || preview.partial || preview.blockers.length || preview.dealId !== deal.id ||
        preview.currentVersion !== deal.version || preview.targetStageId !== targetStage.id) return false
    if (targetStage.semantics === 'lost' && !lostReasons.value.some(reason =>
      reason.id === extra?.lostReasonId && reason.is_active !== false && ['all', 'deal'].includes(reason.entity_scope))) return false
  }
  const signal = scopeController.signal
  const snapshot = { ...deal }
  const previousStageId = deal.stage_id
  let activeVersion = deal.version

  movingDealId.value = deal.id
  notice.value = null
  dealPanelError.value = null
  transitionError.value = null

  // Optimistic update so both source and target stage sums/counts react immediately.
  updateDealRows(deal.id, {
    ...extra?.patchFields,
    stage_id: targetStage.id,
    status: targetStage.semantics,
  })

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

    if (tabForbidden.value || activeTab.value !== 'deals') return false
    updateDealRows(deal.id, {
      ...moved,
      stage_id: moved?.stage_id ?? targetStage.id,
      status: moved?.status ?? targetStage.semantics,
      version: moved?.version ?? activeVersion + 1,
    })
    notice.value = {
      type: 'success',
      text: `Сделка «${deal.title}» переведена на стадию «${targetStage.name}».`,
    }
    return true
  } catch (err) {
    if (signal.aborted || isSalesAbortError(err)) return false
    // Roll back deal to its original stage/version/position so column sums & counts recover.
    if (tabForbidden.value || activeTab.value !== 'deals') return false
    updateDealRows(deal.id, snapshot)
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
          ? () => { void executeDealStageMove(snapshot, targetStage, extra) }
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
  if (!pending || transitionBusy.value || !canMoveDealStages.value) return
  if (amountHidden.value && pending.missingFields.includes('amount_minor')) return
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

  transitionBusy.value = true
  try {
    const ok = await executeDealStageMove(pending.deal, pending.targetStage, {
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
  if (!amountHidden.value && createDealAmount.value.trim()) {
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
  if (tabForbidden.value || activeTab.value !== 'deals') return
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
  if (selectedDealId.value === deal.id) void loadDealTimeline(deal.id)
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
    if (fresh?.id === dealId) {
      dealPanelForbidden.value = false
      updateDealRows(dealId, fresh)
      if (selectedDealId.value === dealId && !selectedDeal.value) selectedDeal.value = toDealRecord(fresh)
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
  dealClosePreview.value = null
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
    if (preview?.dealId !== payload.dealId || preview.targetStageId !== payload.targetStageId ||
        preview.currentVersion !== selectedDeal.value?.version) {
      dealClosePreviewError.value = 'Предпросмотр устарел. Обновите сделку.'
      return
    }
    // EntityDirectory links do not set tasks.subject_ref, which is what close-preview reads.
    const linked = await api.value.listDealRelations(payload.dealId, signal).catch(() => {
      preview.partial = true
      return []
    })
    if (seq !== closePreviewSeq || signal.aborted) return
    const tasks = linked.filter(r => r.target.type === 'tasks.task' && !preview.openTasks.some(t => t.id === r.target.id))
    for (const relation of tasks) {
      const task = await api.value.readLinkedTask(relation.target.id, signal).catch(() => null)
      if (seq !== closePreviewSeq || signal.aborted) return
      if (!task) {
        preview.partial = true
        break
      }
      if (['done', 'completed', 'cancelled', 'canceled', 'archived'].includes(task.status)) continue
      preview.openTasks.push(task)
      preview.blockers.push({ kind: 'open_task', taskId: task.id })
    }
    if (preview.openTasks.length || preview.openActivities.length || preview.activeQuotes.length ||
        preview.blockers.length || preview.partial) preview.canClose = false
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
  if (selectedDeal.value?.id !== payload.dealId || selectedDeal.value.version !== payload.version) return
  const deal: SalesDealRow = { ...selectedDeal.value }
  const epoch = panelEpoch
  const targetStage = dealStages.value.find((s) => s.id === payload.stageId)
  if (!targetStage) return
  const ok = await executeDealStageMove(deal, targetStage, {
    lostReasonId: payload.lostReasonId,
    idempotencyKey: payload.idempotencyKey,
  })
  if (ok && epoch === panelEpoch) {
    dealClosePreview.value = null
    showNextActivityPrompt.value = targetStage.semantics === 'open'
    void loadDealTimeline(payload.dealId)
  }
}

let activitySeq = 0
async function refreshNextActivity(dealId: string) {
  const signal = scopeController.signal
  const seq = ++activitySeq
  const epoch = panelEpoch
  try {
    const items = await api.value.listActivities({ target_type: 'deal', target_id: dealId, status: 'planned' }, signal)
    if (seq !== activitySeq || epoch !== panelEpoch || signal.aborted) return
    const time = (a: typeof items[number]) => a.starts_at ?? a.scheduled_at ?? a.ends_at ?? a.due_at
    const next = items.filter(a => a.status === 'planned').sort((a, b) =>
      (Date.parse(time(a) ?? '') || Infinity) - (Date.parse(time(b) ?? '') || Infinity))[0]
    updateDealRows(dealId, { next_activity_title: next?.subject ?? null, next_activity_at: next ? time(next) : null })
  } catch (err) {
    if (seq === activitySeq && epoch === panelEpoch && !signal.aborted && isSalesForbidden(err)) {
      updateDealRows(dealId, { next_activity_title: null, next_activity_at: null })
    }
  }
}

function taskEntry(link: DealRelation): DealTimelineEntry {
  return {
    id: link.relation_id, source_ref_type: 'task', source_ref_id: link.target.id, source_module: 'tasks',
    title: 'Связанная задача', entry_type: 'task', occurred_at: link.created_at, visibility_scope: 'public_to_record',
    actionable: true,
  }
}

let relationsSeq = 0
async function loadDealRelations(dealId: string) {
  const epoch = panelEpoch
  const seq = ++relationsSeq
  const signal = scopeController.signal
  const current = () => epoch === panelEpoch && seq === relationsSeq && !signal.aborted && selectedDeal.value?.id === dealId
  const links = await api.value.listDealRelations(dealId, signal).catch(() => [])
  if (!current()) return
  linkedTasks.value = links.filter(link => link.target.type === 'tasks.task').map(taskEntry)
  const clients = links.filter(link => link.relation_kind === 'client')
  const source = convertedClients.get(dealId)
  const contactId = selectedDeal.value?.contact_id ?? clients.find(link => link.target.type === 'sales.contact')?.target.id ?? source?.contactId
  const companyId = selectedDeal.value?.crm_company_id ?? clients.find(link => link.target.type === 'sales.company')?.target.id ?? source?.companyId
  if (contactId && !selectedDeal.value?.client_name) {
    const record = await api.value.getContact(contactId, signal).catch(() => null)
    if (current() && record?.id === contactId) updateDealRows(dealId, { contact_id: record.id, client_name: record.full_name })
  }
  if (companyId && current() && !selectedDeal.value?.company_name) {
    const record = await api.value.getCompany(companyId, signal).catch(() => null)
    if (current() && record?.id === companyId) updateDealRows(dealId, { crm_company_id: record.id, company_name: record.name })
  }
}

async function linkClient(client: ClientRef) {
  const id = selectedDealId.value
  if (!id || dealPanelBusy.value || dealsCapabilities.value.can_edit_deal === false) return
  const signal = scopeController.signal
  const epoch = panelEpoch
  dealPanelBusy.value = true
  try {
    const contact = client.entityType === 'contact'
    const name = contact ? (await api.value.getContact(client.id, signal)).full_name
      : (await api.value.getCompany(client.id, signal)).name
    if (epoch !== panelEpoch || signal.aborted) return
    await api.value.linkDealEntity(id, contact ? 'sales.contact' : 'sales.company', client.id, newSalesIdempotencyKey(), signal)
    if (epoch !== panelEpoch || signal.aborted) return
    relationsSeq++
    updateDealRows(id, contact ? { contact_id: client.id, client_name: name } : { crm_company_id: client.id, company_name: name })
    notice.value = { type: 'success', text: 'Клиент связан со сделкой.' }
  } catch (err) {
    if (epoch === panelEpoch && !signal.aborted) dealPanelError.value = getSalesErrorMessage(err, 'Не удалось связать клиента.')
  } finally {
    if (epoch === panelEpoch) dealPanelBusy.value = false
  }
}

function openTimelineEntry(entry: DealTimelineEntry) {
  if (entry.source_ref_id && (entry.source_ref_type === 'task' || entry.source_module === 'tasks')) {
    openTaskId.value = entry.source_ref_id
  } else {
    openEntry.value = entry
  }
}

function closeTask() {
  openTaskId.value = null
  const preview = dealClosePreview.value
  if (preview && selectedDeal.value) {
    void onPanelPreviewClose({ dealId: preview.dealId, targetStageId: preview.targetStageId, expectedVersion: selectedDeal.value.version })
  }
}

async function taskCreated(id: string) {
  const dealId = selectedDealId.value
  if (!dealId || !creatingTask.value) return
  creatingTask.value = false
  openTaskId.value = id
  dealClosePreview.value = null
  const signal = scopeController.signal
  const epoch = panelEpoch
  try {
    const link = await api.value.linkDealEntity(dealId, 'tasks.task', id, newSalesIdempotencyKey('task-link'), signal)
    if (epoch !== panelEpoch || signal.aborted) return
    relationsSeq++
    linkedTasks.value = [taskEntry(link), ...linkedTasks.value]
    if (epoch === panelEpoch && !signal.aborted) void loadDealTimeline(dealId)
  } catch {
    if (epoch === panelEpoch && !signal.aborted) notice.value = { type: 'warning', text: 'Задача создана, но сохранить ссылку в истории не удалось.' }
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
  const epoch = panelEpoch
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
    if (epoch !== panelEpoch || signal.aborted) return
    nextActivityForbidden.value = false
    activitySeq++
    nextActivitySuccessSeq.value++
    const previous = selectedDeal.value?.next_activity_at
    if (!previous || Date.parse(previous) >= Date.parse(payload.startsAt)) {
      updateDealRows(payload.dealId, { next_activity_title: payload.subject, next_activity_at: payload.startsAt })
    }
    dealClosePreview.value = null
    showNextActivityPrompt.value = false
    notice.value = { type: 'success', text: `Дело «${payload.subject}» создано.` }
    void loadDealTimeline(payload.dealId)
  } catch (err) {
    if (epoch !== panelEpoch || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      nextActivityForbidden.value = true
      return
    }
    if (isSalesUnprocessable(err)) {
      nextActivityValidationDetails.value = extractSalesValidationDetails(err)
    }
    nextActivityError.value = getSalesErrorMessage(err, 'Не удалось создать следующее дело.')
  } finally {
    if (epoch === panelEpoch && !signal.aborted) nextActivityBusy.value = false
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
  const epoch = panelEpoch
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
    if (epoch !== panelEpoch || signal.aborted) return
    notice.value = { type: 'success', text: 'Дело отмечено выполненным.' }
    void refreshNextActivity(dealId)
    await loadDealTimeline(dealId)
    if (epoch === panelEpoch && dealClosePreview.value && dealClosePreview.value.dealId === dealId && selectedDeal.value) {
      void onPanelPreviewClose({
        dealId,
        targetStageId: dealClosePreview.value.targetStageId,
        expectedVersion: selectedDeal.value.version,
      })
    }
  } catch (err) {
    if (epoch !== panelEpoch || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      dealTimelineForbidden.value = true
      dealTimeline.value = []
      dealTimelineCursor.value = null
      return
    }
    dealTimelineError.value = getSalesErrorMessage(err, 'Не удалось завершить дело.')
  } finally {
    if (epoch === panelEpoch && !signal.aborted) completingActivityId.value = null
  }
}

async function onPanelCreateNote(payload: { body: string; idempotencyKey: string }): Promise<void> {
  if (!selectedDealId.value) return
  const dealId = selectedDealId.value
  const signal = scopeController.signal
  const epoch = panelEpoch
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
    if (epoch !== panelEpoch || signal.aborted) return
    noteSuccessSeq.value++
    notice.value = { type: 'success', text: 'Заметка сохранена в хронологии.' }
    void loadDealTimeline(dealId)
  } catch (err) {
    if (epoch !== panelEpoch || signal.aborted || isSalesAbortError(err)) return
    if (isSalesForbidden(err)) {
      dealTimelineForbidden.value = true
      dealTimeline.value = []
      dealTimelineCursor.value = null
      return
    }
    noteError.value = getSalesErrorMessage(err, 'Не удалось сохранить заметку.')
  } finally {
    if (epoch === panelEpoch && !signal.aborted) noteBusy.value = false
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
  const epoch = panelEpoch
  if (amountHidden.value && 'amount_minor' in payload.fields) return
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
    if (epoch !== panelEpoch || signal.aborted) return
    updateDealRows(payload.dealId, { ...payload.fields, ...updated })
    dealClosePreview.value = null
    notice.value = { type: 'success', text: 'Поля сделки сохранены.' }
  } catch (err) {
    if (epoch !== panelEpoch || signal.aborted || isSalesAbortError(err)) return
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
    if (epoch === panelEpoch && !signal.aborted) dealPanelBusy.value = false
  }
}

async function loadSavedViews(): Promise<void> {
  if (activeTab.value === 'conversations') return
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
  if (tabForbidden.value || loadError.value || viewId !== activeViewId.value || activeTab.value === 'conversations') return
  const seq = ++viewRequestSeq
  const signal = scopeController.signal
  savedViewFlsError.value = null
  savedViewError.value = null
  savedViewMaskedFields.value = []
  loading.value = true
  try {
    const result = await api.value.executeSavedView(viewId, signal)
    if (seq !== viewRequestSeq || signal.aborted) return
    if (result.entityType !== currentTabMeta.value.entityType || result.viewId !== viewId) {
      throw new Error('Представление не соответствует текущей вкладке.')
    }
    // SavedViews projects user-selected columns only. Recover version and stage from
    // authorized Sales reads without adding off-page records to the base collection.
    const base = activeTab.value === 'deals' ? deals.value : activeTab.value === 'leads' ? leads.value : requests.value
    const byId = new Map(base.map(item => [item.id, item]))
    const tab = activeTab.value
    const rows = await Promise.all(result.rows.map(async row => {
      if (typeof row.id !== 'string') return null
      let record = byId.get(row.id)
      if (!record && (!row.version || (tab === 'deals' && !row.pipeline_id))) {
        record = tab === 'deals' ? await api.value.getDeal(row.id, signal)
          : tab === 'leads' ? await api.value.getLead(row.id, signal) : await api.value.getRequest(row.id, signal)
        if (record.id !== row.id) return null
      }
      const merged: Record<string, unknown> = { ...record, ...row }
      for (const key of result._fls_masked_fields ?? []) delete merged[key]
      return merged
    }))
    if (seq !== viewRequestSeq || signal.aborted) return
    savedViewRows.value = rows.filter((row): row is Record<string, unknown> => row !== null)
    projectedFields.value = Object.keys(result.rows[0] ?? {})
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
  if (activeTab.value !== tab) await syncQuery(tab, null)
}

async function onSelectSavedView(viewId: string | null): Promise<void> {
  await syncQuery(activeTab.value, viewId, { omitTabWhenDeals: !route.query.tab })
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
        ...(activeTab.value === 'deals' ? viewQuery.value : {
          filterAstJson: JSON.stringify({ combinator: 'and', items: [] }),
          sortSpecJson: '[]',
        }),
        displayFields: activeTab.value === 'deals'
          ? ['title', 'stage_id', 'status', 'owner_id', 'updated_at', ...(amountHidden.value ? [] : ['amount_minor', 'currency'])]
          : activeTab.value === 'requests' ? ['subject', 'status'] : ['title', 'status'],
        creatorTimezone: Intl.DateTimeFormat().resolvedOptions().timeZone || 'UTC',
      },
      newSalesIdempotencyKey(),
      signal,
    )
    if (signal.aborted || created.entityType !== currentTabMeta.value.entityType) return
    savedViews.value = [created, ...savedViews.value.filter((v) => v.id !== created.id)]
    saveViewModalOpen.value = false
    await onSelectSavedView(created.id)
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
    contactId: row.contact_id ?? convertedClients.get(row.id)?.contactId ?? null,
    companyId: row.crm_company_id ?? convertedClients.get(row.id)?.companyId ?? null,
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
  sheetSource.value = null
  if (entityType === 'lead') {
    const signal = scopeController.signal
    await syncQuery('leads', null, { dealId: null })
    try {
      const lead = await api.value.getLead(entityId, signal)
      if (!signal.aborted && activeTab.value === 'leads' && !tabForbidden.value && lead.id === entityId) {
        openLeadQualification(lead, new Event('open'))
      }
    } catch (err) {
      if (!signal.aborted) notice.value = { type: 'error', text: getSalesErrorMessage(err, 'Не удалось открыть лид.') }
    }
    return
  }
  await syncQuery('deals', null, { dealId: entityId })
}

async function onConverted(outcome: QualificationOutcome): Promise<void> {
  if (outcome.contactId || outcome.companyId) {
    convertedClients.set(outcome.entity_id, { contactId: outcome.contactId, companyId: outcome.companyId })
  }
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
  if (sheetTriggerEl?.isConnected && !sheetOpen.value && !selectedDealId.value) {
    sheetTriggerEl.focus({ preventScroll: true })
  }
  sheetTriggerEl = null
}

async function reloadSales(): Promise<void> {
  const jobs = [loadTabData(), loadSavedViews()]
  if (activeTab.value === 'deals') jobs.push(loadDealsMeta())
  await Promise.all(jobs)
}

watch(
  () => [selectedDeal.value?.id, tabRequestSeq] as const,
  ([id, seq], previous) => {
    if (previous?.[0] === id && previous[1] === seq) return
    if (!id) return
    void loadDealRelations(id)
    if (!selectedDeal.value?.next_activity_title) void refreshNextActivity(id)
  },
)

watch(
  () => JSON.stringify(session.queryScope),
  async () => {
    resetScopeState()
    await router.replace({
      query: { ...route.query, viewId: undefined, deal: undefined, pipeline: undefined, status: undefined, q: undefined, sort: undefined, dir: undefined },
      hash: route.hash,
    })
    await reloadSales()
  },
)

watch(
  () => route.query,
  (query) => {
    const tab = parseTab(query.tab, query.view)
    const tabChanged = tab !== activeTab.value
    const viewId = typeof query.viewId === 'string' && query.viewId ? query.viewId : null
    const dealId = typeof query.deal === 'string' && query.deal ? query.deal : null
    const dealChanged = dealId !== selectedDealId.value
    const pipeline = typeof query.pipeline === 'string' && query.pipeline ? query.pipeline : null
    const search = typeof query.q === 'string' ? query.q : ''
    const status = parseDealStatus(query.status)
    const sort = parseDealSort(query.sort)
    const dir = parseSortDir(query.dir)
    const filtersChanged = tab === 'deals' && (pipeline !== selectedPipelineId.value ||
      search !== dealSearch.value || status !== dealStatusFilter.value || sort !== dealSort.value || dir !== dealDir.value)
    if (filtersChanged) {
      selectedPipelineId.value = pipeline
      dealSearchInput.value = dealSearch.value = search
      dealStatusFilter.value = status
      dealSort.value = sort
      dealDir.value = dir
    }
    activeDealView.value = parseDealView(query.view)
    if (dealChanged || tabChanged) {
      clearDealSubState()
      selectedDealId.value = dealId
      selectedDeal.value = null
    }
    if (tabChanged || viewId !== activeViewId.value || filtersChanged) {
      activeTab.value = tab
      activeViewId.value = viewId
      savedViewRows.value = null
      savedViewMaskedFields.value = []
      savedViewFlsError.value = null
      savedViewError.value = null
      pendingTransition.value = null
      if (tabChanged) {
        savedViewsSeq++
        savedViews.value = []
        savedViewsLoading.value = false
        tabForbidden.value = null
        notice.value = null
        sheetOpen.value = false
        sheetSource.value = null
        createDealOpen.value = false
        pipelineSettingsOpen.value = false
        saveViewModalOpen.value = false
      }
      void reloadSales()
    } else if (dealChanged && dealId && tab === 'deals' && !tabForbidden.value && !loading.value) {
      const match = visibleDeals.value.find(d => d.id === dealId)
      if (match) selectedDeal.value = toDealRecord(match)
      else void refreshDealDetail(dealId)
      void loadDealTimeline(dealId)
    }
  },
)

onMounted(async () => {
  await syncQuery(activeTab.value, activeViewId.value, { omitTabWhenDeals: !route.query.tab })
  await reloadSales()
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
      v-if="activeTab !== 'conversations' && !tabForbidden"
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
        <FxAlert v-if="amountHidden" type="info" data-deals-amount-redacted>
          Суммы сделок скрыты политикой доступа (FLS).
        </FxAlert>

        <DealPipeline
          v-if="activeDealView === 'pipeline'"
          :deals="visibleDeals"
          :stages="dealStages"
          :amount-redacted="amountHidden"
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
          :columns="viewColumns"
          :sort="dealSort"
          :dir="dealDir"
          :amount-redacted="amountHidden"
          :can-move-stage="canMoveDealStages"
          :moving-deal-id="movingDealId"
          :selected-deal-id="selectedDealId"
          @sort="onDealSort"
          @move-deal="requestDealStageMove"
          @select-deal="openDeal"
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

    <DealPanel
      v-if="activeTab === 'deals' && !tabForbidden && !savedViewFlsError && (selectedDeal || dealPanelForbidden)"
      ref="panel"
      :key="JSON.stringify([session.queryScope, selectedDealId])"
      :api="api"
      :overlay-open="Boolean(activeClient || creatingTask || openTaskId || openEntry)"
      @open-client="activeClient = $event"
      @link-client="linkClient"
      @create-task="creatingTask = true"
      @open-timeline-entry="openTimelineEntry"
      @open-task="openTaskId = $event"
      :deal="selectedDeal"
      :stages="dealPanelStages"
      :lost-reasons="lostReasons"
      :can-move-stage="canMoveDealStages"
      :can-edit-deal="dealsCapabilities.can_edit_deal !== false"
      :amount-redacted="amountHidden"
      :forbidden="dealPanelForbidden"
      :timeline="timelineEntries"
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

    <SalesClientSheet
      v-if="activeClient"
      :key="activeClient.entityType + activeClient.id"
      :api="api"
      :client="activeClient"
      @close="activeClient = null"
      @open-client="activeClient = $event"
      @merged="loadTabData"
    />
    <FxSheet :show="creatingTask" title="Новая задача" @close="creatingTask = false">
      <template v-if="creatingTask">
        <FxText>Ссылка на задачу появится в истории сделки.</FxText>
        <component :is="TaskForm" v-if="TaskForm" project-id="" @created="taskCreated" @close="creatingTask = false" />
      </template>
    </FxSheet>
    <component :is="TaskPanel" v-if="openTaskId && TaskPanel" :id="openTaskId" show @close="closeTask" />
    <FxSheet :show="Boolean(openEntry)" :title="openEntry?.title || 'Запись истории'" @close="openEntry = null">
      <p v-if="openEntry">{{ openEntry.occurred_at }} · {{ openEntry.status }} {{ openEntry.body }}</p>
    </FxSheet>

    <QualificationSheet
      :show="sheetOpen"
      :source="sheetSource"
      :lead-mode="effectiveLeadMode"
      :api="api"
      @close="sheetOpen = false"
      @after-leave="onSheetAfterLeave"
      @open-client="activeClient = $event"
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

        <label v-if="!amountHidden && pendingTransition.missingFields.includes('amount_minor')" class="fx-sales-field">
          <span>Сумма ({{ pendingTransition.deal.currency || 'RUB' }})</span>
          <FxInput
            v-model:value="transitionAmountInput"
            placeholder="Например: 15000.00"
            data-transition-amount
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

        <label v-if="!amountHidden" class="fx-sales-field">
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
        :view-query="viewQuery"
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
