<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxNameModal from '~/components/ui/FxNameModal.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSurface from '~/components/ui/FxSurface.vue'
import { FxFlex, FxSelect, FxTable, FxTag, FxText } from '~/components/ui/controls'
import { useSessionStore } from '~/stores/session.store'
import {
  createSalesApi,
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
  type LeadMode,
  type QualificationOutcome,
  type QualificationSource,
  type SalesApi,
  type SalesConversationRow,
  type SalesLeadRow,
  type SalesMeta,
  type SalesRequestRow,
  type SalesTab,
  type SavedViewItem,
} from './ClientPicker.vue'
import QualificationSheet from './QualificationSheet.vue'

interface SalesNotice {
  type: 'success' | 'info' | 'warning' | 'error'
  text: string
  retry?: () => void
}

const TAB_ITEMS: readonly { id: SalesTab; label: string; entityType: string; icon: string }[] = [
  { id: 'requests', label: 'Обращения', entityType: 'sales.request', icon: 'list' },
  { id: 'conversations', label: 'Входящие', entityType: 'crm.conversation', icon: 'messages' },
  { id: 'leads', label: 'Лиды', entityType: 'crm.lead', icon: 'flag' },
]

const LEAD_MODE_OPTIONS: readonly { value: LeadMode; label: string; hint: string }[] = [
  { value: 'enabled', label: 'Классический (с лидами)', hint: 'Обращение → Лид → Сделка' },
  { value: 'graceful_drain', label: 'Прямой (graceful drain)', hint: 'Обращение → Сделка, старые лиды дорабатываются' },
  { value: 'batch_convert_to_deals', label: 'Пакетная конверсия', hint: 'Обращение → Сделка + пакетный перевод лидов' },
]

function parseTab(raw: unknown): SalesTab {
  if (raw === 'conversations' || raw === 'leads' || raw === 'requests') return raw
  return 'requests'
}

const route = useRoute()
const router = useRouter()
const session = useSessionStore()

let scopeController = new AbortController()
let tabRequestSeq = 0
let savedViewsSeq = 0
let viewRequestSeq = 0
const api = shallowRef<SalesApi>(createSalesApi({ signal: scopeController.signal }))

const activeTab = ref<SalesTab>(parseTab(route.query.tab))
const activeViewId = ref<string | null>(
  typeof route.query.viewId === 'string' && route.query.viewId ? route.query.viewId : null,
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
  if (activeTab.value === 'requests') return visibleRequests.value.length ? 'ready' : 'empty'
  if (activeTab.value === 'conversations') return visibleConversations.value.length ? 'ready' : 'empty'
  return visibleLeads.value.length ? 'ready' : 'empty'
})

function forbiddenCopyForTab(tab: SalesTab): string {
  if (tab === 'conversations') {
    return 'Доступ к входящим диалогам запрещён (403). Содержимое и фрагменты переписки скрыты.'
  }
  if (tab === 'leads') {
    return 'Доступ к лидам запрещён (403).'
  }
  return 'Доступ к обращениям запрещён (403).'
}

function clearRowsForTab(tab: SalesTab): void {
  if (tab === 'requests') requests.value = []
  else if (tab === 'conversations') conversations.value = []
  else leads.value = []
}

function resetScopeState(): void {
  scopeController.abort()
  scopeController = new AbortController()
  tabRequestSeq++
  savedViewsSeq++
  viewRequestSeq++
  api.value = createSalesApi({ signal: scopeController.signal })

  requests.value = []
  conversations.value = []
  leads.value = []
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

async function syncQuery(tab: SalesTab, viewId: string | null): Promise<void> {
  if (route.query.tab === tab && route.query.viewId === (viewId ?? undefined)) return
  await router.replace({
    query: { ...route.query, tab, viewId: viewId ?? undefined },
    hash: route.hash,
  })
}

async function loadTabData(): Promise<void> {
  const tab = activeTab.value
  const seq = ++tabRequestSeq
  const signal = scopeController.signal
  loading.value = true
  loadError.value = null
  tabForbidden.value = null
  try {
    if (tab === 'requests') {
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
      // Fail closed: wipe any stale rows and close qualification drawer for this forbidden tab.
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
  await syncQuery(tab, null)
  await Promise.all([loadTabData(), loadSavedViews()])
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
          activeTab.value === 'requests'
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
    await Promise.all([loadTabData(), loadSavedViews()])
    if (activeViewId.value) {
      await executeView(activeViewId.value)
    }
  },
)

watch(
  () => [route.query.tab, route.query.viewId] as const,
  async ([nextTabRaw, nextViewRaw]) => {
    const nextTab = parseTab(nextTabRaw)
    const nextView = typeof nextViewRaw === 'string' && nextViewRaw ? nextViewRaw : null
    if (nextTab === activeTab.value && nextView === activeViewId.value) return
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
    }
    if (nextView) await executeView(nextView)
    else await loadTabData()
  },
)

onMounted(async () => {
  await syncQuery(activeTab.value, activeViewId.value)
  await Promise.all([loadTabData(), loadSavedViews()])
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
      v-if="canManageLeadMode"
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

    <FxAlert v-if="tabForbidden" type="error" data-sales-forbidden>
      {{ tabForbidden }}
    </FxAlert>

    <FxSurface :state="surfaceState" label="Список квалификации" @retry="loadTabData">
      <template #empty>
        <FxEmptyState
          icon="list"
          title="Записей пока нет"
          description="Новые обращения, входящие диалоги и лиды появятся здесь."
        />
      </template>

      <div v-if="!tabForbidden && !savedViewFlsError && activeTab === 'requests'" class="fx-sales-table-wrap">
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
