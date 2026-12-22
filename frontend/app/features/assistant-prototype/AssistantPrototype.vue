<script lang="ts">
export const ASSISTANT_PROTOTYPE_MARKER_LABEL =
  'Макет · демо-данные / не выполняет реальных действий'

export type AssistantTab = 'dialogs' | 'knowledge' | 'actions'

export type KnowledgeSourceStatus = 'active' | 'stale' | 'revoked'
export type KnowledgeSourceScope = 'crm' | 'documents' | 'policies' | 'tasks'

export interface AssistantDemoCompany {
  readonly id: string
  readonly name: string
}

export interface KnowledgeSourceRecord {
  readonly id: string
  readonly companyId: string
  readonly title: string
  readonly typeLabel: string
  readonly scope: KnowledgeSourceScope
  readonly scopeLabel: string
  readonly accessGroup: string
  readonly owner: string
  readonly updatedAt: string
  readonly excerpt: string
  readonly objectRef: string
  readonly baseStatus: Exclude<KnowledgeSourceStatus, 'revoked'>
  status: KnowledgeSourceStatus
}

export type MessageGrounding = 'grounded' | 'ungrounded'

export interface DialogCitation {
  readonly sourceId: string
  readonly label: string
}

export interface DialogObjectLink {
  readonly id: string
  readonly kind: 'deal' | 'task' | 'document'
  readonly label: string
}

export interface DialogMessage {
  readonly id: string
  readonly role: 'user' | 'assistant'
  readonly text: string
  readonly at: string
  readonly grounding?: MessageGrounding
  readonly citations?: readonly DialogCitation[]
  readonly objects?: readonly DialogObjectLink[]
}

export interface AssistantDialogRecord {
  readonly id: string
  readonly companyId: string
  readonly title: string
  readonly topic: string
  readonly updatedAt: string
  messages: DialogMessage[]
}

export type ProposedActionStatus = 'pending' | 'confirmed' | 'cancelled' | 'failed'

export interface ActionFieldDiff {
  readonly field: string
  readonly before: string
  readonly after: string
}

export interface ProposedActionRecord {
  readonly id: string
  readonly companyId: string
  readonly title: string
  readonly kindLabel: string
  readonly targetLabel: string
  readonly recipient: string
  readonly impactSummary: string
  readonly sourceId: string | null
  readonly createdAt: string
  readonly diffs: readonly ActionFieldDiff[]
  status: ProposedActionStatus
  attempts: number
  lastError: string | null
  updatedAt: string
}

export interface AssistantLocalLogEntry {
  readonly id: string
  readonly at: string
  readonly category: 'dialog' | 'knowledge' | 'action' | 'context'
  readonly message: string
  readonly tone: 'info' | 'success' | 'warning'
}

export interface AssistantPrototypeProps {
  initialTab?: AssistantTab
  companyId?: string
  companyName?: string
  demoSources?: readonly KnowledgeSourceRecord[]
  demoDialogs?: readonly AssistantDialogRecord[]
  demoActions?: readonly ProposedActionRecord[]
}

export const ASSISTANT_DEMO_COMPANIES: readonly AssistantDemoCompany[] = [
  { id: 'demo-acme', name: 'ООО «Вектор» (демо)' },
  { id: 'demo-north', name: 'АО «Север-Сервис» (демо)' },
]

export const KNOWLEDGE_STATUS_LABELS: Readonly<Record<KnowledgeSourceStatus, string>> = {
  active: 'Актуально',
  stale: 'Устаревает',
  revoked: 'Отозван',
}

export const KNOWLEDGE_SCOPE_LABELS: Readonly<Record<KnowledgeSourceScope, string>> = {
  crm: 'CRM и сделки',
  documents: 'Документы',
  policies: 'Регламенты',
  tasks: 'Задачи',
}

export const ACTION_STATUS_LABELS: Readonly<Record<ProposedActionStatus, string>> = {
  pending: 'Ожидает подтверждения',
  confirmed: 'Подтверждено в макете',
  cancelled: 'Отменено',
  failed: 'Сбой в макете',
}

export const ACTION_STATUS_TAG_TYPES: Readonly<
  Record<ProposedActionStatus, 'warning' | 'success' | 'default' | 'error'>
> = {
  pending: 'warning',
  confirmed: 'success',
  cancelled: 'default',
  failed: 'error',
}

export const KNOWLEDGE_STATUS_TAG_TYPES: Readonly<
  Record<KnowledgeSourceStatus, 'success' | 'warning' | 'error'>
> = {
  active: 'success',
  stale: 'warning',
  revoked: 'error',
}

export function cloneKnowledgeSource(src: KnowledgeSourceRecord): KnowledgeSourceRecord {
  return { ...src }
}

export function cloneDialog(dlg: AssistantDialogRecord): AssistantDialogRecord {
  return {
    ...dlg,
    messages: dlg.messages.map((m) => ({
      ...m,
      citations: m.citations ? m.citations.map((c) => ({ ...c })) : undefined,
      objects: m.objects ? m.objects.map((o) => ({ ...o })) : undefined,
    })),
  }
}

export function cloneProposedAction(act: ProposedActionRecord): ProposedActionRecord {
  return {
    ...act,
    diffs: act.diffs.map((d) => ({ ...d })),
  }
}

export function createDemoKnowledgeSources(companyId = 'demo-acme'): KnowledgeSourceRecord[] {
  if (companyId === 'demo-north') {
    return [
      {
        id: 'src-north-sla',
        companyId,
        title: 'SLA выездного обслуживания 2026',
        typeLabel: 'Регламент',
        scope: 'policies',
        scopeLabel: KNOWLEDGE_SCOPE_LABELS.policies,
        accessGroup: 'Служба поддержки',
        owner: 'Игорь Белов',
        updatedAt: '2026-12-18 10:15',
        excerpt:
          'Приоритетные заявки уровня P1 принимаются в работу за 15 минут. Выезд инженера согласуется с диспетчером и фиксируется в карточке задачи.',
        objectRef: 'DOC-N-104',
        baseStatus: 'active',
        status: 'active',
      },
      {
        id: 'src-north-price',
        companyId,
        title: 'Прайс-лист запчастей (архивный)',
        typeLabel: 'Документ',
        scope: 'documents',
        scopeLabel: KNOWLEDGE_SCOPE_LABELS.documents,
        accessGroup: 'Ограниченный доступ',
        owner: 'Елена Морозова',
        updatedAt: '2026-08-03 16:40',
        excerpt:
          'Архивная выгрузка стоимости комплектующих до пересмотра ставок IV квартала. Использование в расчётах запрещено.',
        objectRef: 'DOC-N-088',
        baseStatus: 'stale',
        status: 'revoked',
      },
    ]
  }

  return [
    {
      id: 'src-onboarding-reg',
      companyId,
      title: 'Регламент передачи сделки в проект',
      typeLabel: 'Регламент',
      scope: 'policies',
      scopeLabel: KNOWLEDGE_SCOPE_LABELS.policies,
      accessGroup: 'Отдел продаж и проекты',
      owner: 'Ольга Смирнова',
      updatedAt: '2026-12-20 11:30',
      excerpt:
        'После подписания договора менеджер передаёт карточку сделки #418 руководителю проекта и создаёт стартовую задачу с чек-листом запуска в течение 1 рабочего дня.',
      objectRef: 'REG-2026-14',
      baseStatus: 'active',
      status: 'active',
    },
    {
      id: 'src-deal-418',
      companyId,
      title: 'Протокол встречи по сделке #418',
      typeLabel: 'CRM-выборка',
      scope: 'crm',
      scopeLabel: KNOWLEDGE_SCOPE_LABELS.crm,
      accessGroup: 'Команда сделки #418',
      owner: 'Анна Соколова',
      updatedAt: '2026-12-22 15:10',
      excerpt:
        'Клиент подтвердил пилот на 30 рабочих мест. Контрольный срок согласования сметы — 26 декабря 2026 года, ответственный со стороны заказчика — М. Орлов.',
      objectRef: 'Сделка #418',
      baseStatus: 'active',
      status: 'active',
    },
    {
      id: 'src-discounts-2025',
      companyId,
      title: 'Регламент скидок 2025 (отозван)',
      typeLabel: 'Регламент',
      scope: 'policies',
      scopeLabel: KNOWLEDGE_SCOPE_LABELS.policies,
      accessGroup: 'Только руководители',
      owner: 'Дмитрий Волков',
      updatedAt: '2025-11-12 09:45',
      excerpt:
        'Скрытый текст устаревшей политики скидок 2025 года. Доступ отозван службой безопасности; цитирование недопустимо.',
      objectRef: 'REG-2025-07',
      baseStatus: 'stale',
      status: 'revoked',
    },
    {
      id: 'src-tasks-checklist',
      companyId,
      title: 'Чек-лист закрытия спринта задач',
      typeLabel: 'База задач',
      scope: 'tasks',
      scopeLabel: KNOWLEDGE_SCOPE_LABELS.tasks,
      accessGroup: 'Все сотрудники',
      owner: 'Павел Кузнецов',
      updatedAt: '2026-11-05 18:00',
      excerpt:
        'Перед закрытием задачи проверить привязку к договору, заполнить трудоёмкость и отметить результат в комментарии. Требуется актуализация под новый шаблон.',
      objectRef: 'DOC-T-031',
      baseStatus: 'stale',
      status: 'stale',
    },
  ]
}

export function createDemoDialogs(companyId = 'demo-acme'): AssistantDialogRecord[] {
  if (companyId === 'demo-north') {
    return [
      {
        id: 'dlg-north-sla',
        companyId,
        title: 'Сроки реакции по заявке P1',
        topic: 'Поддержка · SLA',
        updatedAt: '2026-12-22 12:10',
        messages: [
          {
            id: 'msg-n1',
            role: 'user',
            text: 'Какой нормативный срок реакции на заявку уровня P1?',
            at: '12:08',
          },
          {
            id: 'msg-n2',
            role: 'assistant',
            text: 'По действующему регламенту заявка уровня P1 принимается в работу за 15 минут; выезд инженера согласуется с диспетчером.',
            at: '12:09',
            grounding: 'grounded',
            citations: [{ sourceId: 'src-north-sla', label: 'SLA выездного обслуживания 2026' }],
            objects: [{ id: 'obj-n-task', kind: 'task', label: 'Задача #N-88' }],
          },
        ],
      },
    ]
  }

  return [
    {
      id: 'dlg-deal-handoff',
      companyId,
      title: 'Передача сделки #418 и условия запуска',
      topic: 'Продажи → Проекты',
      updatedAt: '2026-12-22 16:40',
      messages: [
        {
          id: 'm1',
          role: 'user',
          text: 'Напомни, какие шаги нужны после встречи по сделке #418 и какие сроки согласовали?',
          at: '16:36',
        },
        {
          id: 'm2',
          role: 'assistant',
          text: 'Клиент подтвердил пилот на 30 рабочих мест; согласование сметы намечено на 26 декабря 2026. По регламенту после подписания нужно передать карточку сделки руководителю проекта и поставить стартовую задачу в течение 1 рабочего дня.',
          at: '16:37',
          grounding: 'grounded',
          citations: [
            { sourceId: 'src-deal-418', label: 'Протокол встречи по сделке #418' },
            { sourceId: 'src-onboarding-reg', label: 'Регламент передачи сделки в проект' },
          ],
          objects: [
            { id: 'obj-deal-418', kind: 'deal', label: 'Сделка #418' },
            { id: 'obj-task-204', kind: 'task', label: 'Задача #T-204' },
          ],
        },
        {
          id: 'm3',
          role: 'user',
          text: 'Можно ли применить максимальную скидку по старому регламенту 2025 года?',
          at: '16:38',
        },
        {
          id: 'm4',
          role: 'assistant',
          text: 'Источник «Регламент скидок 2025» был отозван. Содержимое скрыто — не опирайтесь на этот ответ при согласовании цены.',
          at: '16:39',
          grounding: 'grounded',
          citations: [{ sourceId: 'src-discounts-2025', label: 'Регламент скидок 2025 (отозван)' }],
          objects: [{ id: 'obj-deal-418b', kind: 'deal', label: 'Сделка #418' }],
        },
      ],
    },
    {
      id: 'dlg-ungrounded-forecast',
      companyId,
      title: 'Вопрос о прогнозе бюджета 2027',
      topic: 'Без подтверждённых источников',
      updatedAt: '2026-12-22 14:05',
      messages: [
        {
          id: 'm5',
          role: 'user',
          text: 'Какой бюджет на закупки утверждён на III квартал 2027 года?',
          at: '14:04',
        },
        {
          id: 'm6',
          role: 'assistant',
          text: 'У меня нет подтверждённых источников по бюджету III квартала 2027 года. Предположительные цифры не сформированы — ответ без основания.',
          at: '14:05',
          grounding: 'ungrounded',
          citations: [],
          objects: [],
        },
      ],
    },
  ]
}

export function createDemoProposedActions(companyId = 'demo-acme'): ProposedActionRecord[] {
  if (companyId === 'demo-north') {
    return [
      {
        id: 'act-north-1',
        companyId,
        title: 'Назначить диспетчера по заявке #N-88',
        kindLabel: 'Обновление задачи',
        targetLabel: 'Задача #N-88 · Выезд инженера',
        recipient: 'Игорь Белов',
        impactSummary:
          'В реальной системе изменится исполнитель и срок реакции. В данном макете изменения сохраняются только локально.',
        sourceId: 'src-north-sla',
        createdAt: '2026-12-22 12:12',
        diffs: [
          { field: 'Исполнитель', before: 'Не назначен', after: 'Игорь Белов' },
          { field: 'Норматив реакции', before: '—', after: '15 мин (P1)' },
        ],
        status: 'pending',
        attempts: 1,
        lastError: null,
        updatedAt: '2026-12-22 12:12',
      },
    ]
  }

  return [
    {
      id: 'act-update-task-204',
      companyId,
      title: 'Обновить срок и ответственного в задаче #T-204',
      kindLabel: 'Обновление задачи',
      targetLabel: 'Задача #T-204 · Подготовка сметы пилота',
      recipient: 'Анна Соколова',
      impactSummary:
        'Предлагается перенести срок задачи на 26.12.2026 и закрепить Анну Соколову. Реальная задача в CRM не изменится.',
      sourceId: 'src-deal-418',
      createdAt: '2026-12-22 16:40',
      diffs: [
        { field: 'Срок исполнения', before: '23.12.2026', after: '26.12.2026' },
        { field: 'Ответственный', before: 'Павел Кузнецов', after: 'Анна Соколова' },
        { field: 'Приоритет', before: 'Обычный', after: 'Высокий' },
      ],
      status: 'pending',
      attempts: 1,
      lastError: null,
      updatedAt: '2026-12-22 16:40',
    },
    {
      id: 'act-apply-discount',
      companyId,
      title: 'Применить скидку 12% по сделке #418',
      kindLabel: 'Обновление сделки',
      targetLabel: 'Сделка #418 · ООО «Вектор»',
      recipient: 'Дмитрий Волков (согласование)',
      impactSummary:
        'Действие опирается на отозванный источник. Требуется ручная проверка руководителя перед подтверждением.',
      sourceId: 'src-discounts-2025',
      createdAt: '2026-12-22 16:41',
      diffs: [
        { field: 'Скидка', before: '0%', after: '12%' },
        { field: 'Сумма сделки', before: '1 200 000 ₽', after: '1 056 000 ₽' },
      ],
      status: 'cancelled',
      attempts: 1,
      lastError: null,
      updatedAt: '2026-12-22 16:42',
    },
    {
      id: 'act-send-checklist',
      companyId,
      title: 'Отправить черновик чек-листа запуска',
      kindLabel: 'Черновик уведомления',
      targetLabel: 'Команда проекта #P-12',
      recipient: 'Ольга Смирнова, Павел Кузнецов',
      impactSummary:
        'Предыдущая локальная попытка завершилась симулированным сбоем. Повтор вернёт предложение в очередь на проверку.',
      sourceId: 'src-onboarding-reg',
      createdAt: '2026-12-22 16:20',
      diffs: [
        { field: 'Статус отправки', before: 'Черновик', after: 'Готово к проверке' },
        { field: 'Шаблон', before: '—', after: 'Передача сделки в проект v2' },
      ],
      status: 'failed',
      attempts: 1,
      lastError: 'Локальная симуляция сбоя: очередь недоступна — повторите действие.',
      updatedAt: '2026-12-22 16:25',
    },
  ]
}

export function resolveCitationStatus(
  citation: DialogCitation,
  sources: readonly KnowledgeSourceRecord[],
): KnowledgeSourceStatus | 'missing' {
  const found = sources.find((s) => s.id === citation.sourceId)
  return found ? found.status : 'missing'
}

export function evaluateMessageGrounding(
  message: DialogMessage,
  sources: readonly KnowledgeSourceRecord[],
): 'grounded' | 'has_revoked' | 'ungrounded' {
  if (message.grounding === 'ungrounded' || !message.citations || message.citations.length === 0) {
    return 'ungrounded'
  }
  const hasInvalid = message.citations.some((c) => {
    const status = resolveCitationStatus(c, sources)
    return status === 'revoked' || status === 'missing'
  })
  return hasInvalid ? 'has_revoked' : 'grounded'
}

export function buildLocalPreviewReply(
  prompt: string,
  sources: readonly KnowledgeSourceRecord[],
): {
  text: string
  grounding: MessageGrounding
  citations: DialogCitation[]
} {
  const needle = prompt.trim().toLowerCase()
  const tokens = needle.split(/\s+/).filter((t) => t.length >= 4)
  let matchedActive: KnowledgeSourceRecord | null = null
  let bestScore = 0
  for (const s of sources) {
    if (s.status === 'revoked') continue
    const haystack = `${s.title} ${s.excerpt} ${s.scopeLabel} ${s.objectRef}`.toLowerCase()
    const score = tokens.reduce((acc, tok) => (haystack.includes(tok) ? acc + 1 : acc), 0)
    if (score > bestScore) {
      bestScore = score
      matchedActive = s
    }
  }
  if (matchedActive) {
    return {
      text: `Локальный предпросмотр (без модели): найден доступный источник «${matchedActive.title}». Выдержка: ${matchedActive.excerpt}`,
      grounding: 'grounded',
      citations: [{ sourceId: matchedActive.id, label: matchedActive.title }],
    }
  }
  return {
    text: 'Ответ без основания: по вашему запросу нет доступных (не отозванных) демо-источников. В макете запросы не передаются модели и не создают данных в CRM.',
    grounding: 'ungrounded',
    citations: [],
  }
}
</script>

<script setup lang="ts">
import {
  AlertTriangle,
  ArrowRightLeft,
  Ban,
  BookOpen,
  RefreshCw,
  ShieldAlert,
} from 'lucide-vue-next'
import type { Pinia } from 'pinia'
import { computed, getCurrentInstance, ref, watch } from 'vue'
import {
  FxCard,
  FxDrawer,
  FxDrawerContent,
  FxIconBox,
  FxModal,
  FxSelect,
  FxTag,
  FxTextField,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import { useShellStore } from '~/stores/shell.store'

const props = withDefaults(defineProps<AssistantPrototypeProps>(), {
  initialTab: 'dialogs',
  companyId: undefined,
  companyName: undefined,
  demoSources: undefined,
  demoDialogs: undefined,
  demoActions: undefined,
})

const currentPinia =
  (getCurrentInstance()?.appContext.config.globalProperties.$pinia as Pinia | undefined) ?? null

const shellCompanyContext = computed<{ id: string | null; name: string | null }>(() => {
  if (!currentPinia) return { id: null, name: null }
  try {
    const shell = useShellStore(currentPinia)
    const ctx = shell.bootstrap?.context
    return {
      id: ctx?.company_id ?? null,
      name: ctx?.company_name ?? null,
    }
  } catch {
    return { id: null, name: null }
  }
})

const localCompanyId = ref<string>(props.companyId ?? shellCompanyContext.value.id ?? 'demo-acme')

const effectiveCompanyId = computed<string>(
  () => props.companyId ?? shellCompanyContext.value.id ?? localCompanyId.value,
)

const displayCompanyName = computed<string>(() => {
  if (props.companyName) return props.companyName
  if (shellCompanyContext.value.name) return shellCompanyContext.value.name
  return (
    ASSISTANT_DEMO_COMPANIES.find((c) => c.id === effectiveCompanyId.value)?.name ??
    effectiveCompanyId.value
  )
})

const activeTab = ref<AssistantTab>(props.initialTab)
watch(
  () => props.initialTab,
  (next) => {
    activeTab.value = next
  },
)

function buildSources(cid: string): KnowledgeSourceRecord[] {
  return props.demoSources
    ? props.demoSources.map(cloneKnowledgeSource)
    : createDemoKnowledgeSources(cid)
}

function buildDialogs(cid: string): AssistantDialogRecord[] {
  return props.demoDialogs ? props.demoDialogs.map(cloneDialog) : createDemoDialogs(cid)
}

function buildActions(cid: string): ProposedActionRecord[] {
  return props.demoActions
    ? props.demoActions.map(cloneProposedAction)
    : createDemoProposedActions(cid)
}

const sources = ref<KnowledgeSourceRecord[]>(buildSources(effectiveCompanyId.value))
const dialogs = ref<AssistantDialogRecord[]>(buildDialogs(effectiveCompanyId.value))
const actions = ref<ProposedActionRecord[]>(buildActions(effectiveCompanyId.value))

const dialogSearch = ref('')
const knowledgeSearch = ref('')
const knowledgeStatusFilter = ref<KnowledgeSourceStatus | 'all'>('all')
const knowledgeScopeFilter = ref<KnowledgeSourceScope | 'all'>('all')
const actionStatusFilter = ref<ProposedActionStatus | 'all'>('all')

const selectedDialogId = ref<string>(dialogs.value[0]?.id ?? '')
const openedSourceId = ref<string | null>(null)
const draftPrompt = ref('')
const confirmActionId = ref<string | null>(null)
const companyClearedNotice = ref<string | null>(null)
const statusFeedback = ref<{ tone: 'info' | 'success' | 'warning'; text: string } | null>(null)
const logSeq = ref(1)
const localLog = ref<AssistantLocalLogEntry[]>([])

const TABS: readonly { id: AssistantTab; label: string; routeHint: string; icon: string }[] = [
  { id: 'dialogs', label: 'Диалоги', routeHint: '/assistant/dialogs', icon: 'messages' },
  { id: 'knowledge', label: 'Источники знаний', routeHint: '/assistant/knowledge', icon: 'file' },
  { id: 'actions', label: 'Предложенные действия', routeHint: '/assistant/actions', icon: 'check-square' },
]

function nowLabel(): string {
  const d = new Date()
  const hh = String(d.getHours()).padStart(2, '0')
  const mm = String(d.getMinutes()).padStart(2, '0')
  return `${hh}:${mm}`
}

function appendLog(
  category: AssistantLocalLogEntry['category'],
  message: string,
  tone: AssistantLocalLogEntry['tone'] = 'info',
) {
  localLog.value.unshift({
    id: `log-${logSeq.value++}`,
    at: nowLabel(),
    category,
    message,
    tone,
  })
}

function clearContextForCompany(nextCompanyId: string) {
  sources.value = buildSources(nextCompanyId)
  dialogs.value = buildDialogs(nextCompanyId)
  actions.value = buildActions(nextCompanyId)
  dialogSearch.value = ''
  knowledgeSearch.value = ''
  knowledgeStatusFilter.value = 'all'
  knowledgeScopeFilter.value = 'all'
  actionStatusFilter.value = 'all'
  selectedDialogId.value = ''
  openedSourceId.value = null
  draftPrompt.value = ''
  confirmActionId.value = null
  statusFeedback.value = null
  localLog.value = []
  companyClearedNotice.value =
    'Контекст очищен после смены компании. Черновик, выбранный диалог, открытый источник, подтверждение действия и локальный журнал сброшены.'
}

watch(effectiveCompanyId, (next, prev) => {
  if (next !== prev) {
    clearContextForCompany(next)
  }
})

function switchDemoCompany(nextId: string) {
  if (!nextId || nextId === localCompanyId.value) return
  localCompanyId.value = nextId
}

const filteredDialogs = computed(() => {
  const q = dialogSearch.value.trim().toLowerCase()
  if (!q) return dialogs.value
  return dialogs.value.filter(
    (d) =>
      d.title.toLowerCase().includes(q) ||
      d.topic.toLowerCase().includes(q) ||
      d.messages.some((m) => m.text.toLowerCase().includes(q)),
  )
})

const activeDialog = computed<AssistantDialogRecord | null>(
  () => dialogs.value.find((d) => d.id === selectedDialogId.value) ?? null,
)

const filteredSources = computed(() => {
  const q = knowledgeSearch.value.trim().toLowerCase()
  return sources.value.filter((s) => {
    if (knowledgeStatusFilter.value !== 'all' && s.status !== knowledgeStatusFilter.value) {
      return false
    }
    if (knowledgeScopeFilter.value !== 'all' && s.scope !== knowledgeScopeFilter.value) {
      return false
    }
    if (!q) return true
    return `${s.title} ${s.owner} ${s.accessGroup} ${s.objectRef}`.toLowerCase().includes(q)
  })
})

const filteredActions = computed(() => {
  if (actionStatusFilter.value === 'all') return actions.value
  return actions.value.filter((a) => a.status === actionStatusFilter.value)
})

const openedSource = computed<KnowledgeSourceRecord | null>(
  () => sources.value.find((s) => s.id === openedSourceId.value) ?? null,
)

const confirmAction = computed<ProposedActionRecord | null>(
  () => actions.value.find((a) => a.id === confirmActionId.value) ?? null,
)

const confirmActionSource = computed<KnowledgeSourceRecord | null>(() => {
  const sid = confirmAction.value?.sourceId
  return sid ? (sources.value.find((s) => s.id === sid) ?? null) : null
})

const actionCounts = computed(() => {
  let pending = 0
  let confirmed = 0
  let cancelled = 0
  let failed = 0
  for (const a of actions.value) {
    if (a.status === 'pending') pending++
    else if (a.status === 'confirmed') confirmed++
    else if (a.status === 'cancelled') cancelled++
    else if (a.status === 'failed') failed++
  }
  return { pending, confirmed, cancelled, failed }
})

const statusFilterOptions = [
  { label: 'Все статусы', value: 'all' },
  { label: 'Актуально', value: 'active' },
  { label: 'Устаревает', value: 'stale' },
  { label: 'Отозван', value: 'revoked' },
]

const scopeFilterOptions = [
  { label: 'Все области', value: 'all' },
  ...Object.entries(KNOWLEDGE_SCOPE_LABELS).map(([value, label]) => ({ label, value })),
]

const actionFilterOptions = [
  { label: 'Все действия', value: 'all' },
  ...Object.entries(ACTION_STATUS_LABELS).map(([value, label]) => ({ label, value })),
]

const demoCompanyOptions = ASSISTANT_DEMO_COMPANIES.map((c) => ({
  label: c.name,
  value: c.id,
}))

function dialogBadges(dialog: AssistantDialogRecord): { revoked: boolean; ungrounded: boolean } {
  let revoked = false
  let ungrounded = false
  for (const msg of dialog.messages) {
    if (msg.role !== 'assistant') continue
    const state = evaluateMessageGrounding(msg, sources.value)
    if (state === 'has_revoked') revoked = true
    if (state === 'ungrounded') ungrounded = true
  }
  return { revoked, ungrounded }
}

function getSourceById(id: string | null): KnowledgeSourceRecord | null {
  if (!id) return null
  return sources.value.find((s) => s.id === id) ?? null
}

function openSourceViewer(sourceId: string) {
  openedSourceId.value = sourceId
}

function closeSourceViewer() {
  openedSourceId.value = null
}

function toggleSourceRevoke(sourceId: string) {
  const src = sources.value.find((s) => s.id === sourceId)
  if (!src) return
  if (src.status === 'revoked') {
    src.status = src.baseStatus
    statusFeedback.value = {
      tone: 'success',
      text: `Источник «${src.title}» восстановлен в макете.`,
    }
    appendLog('knowledge', `Восстановлен источник «${src.title}» (локально)`, 'success')
  } else {
    src.status = 'revoked'
    statusFeedback.value = {
      tone: 'warning',
      text: `Источник «${src.title}» отозван в макете. Ссылки в диалогах отмечены предупреждением.`,
    }
    appendLog('knowledge', `Отозван источник «${src.title}» (локально)`, 'warning')
  }
}

function sendLocalPrompt() {
  const text = draftPrompt.value.trim()
  if (!text) return
  let target = activeDialog.value
  if (!target) {
    const newId = `dlg-local-${Date.now()}`
    target = {
      id: newId,
      companyId: effectiveCompanyId.value,
      title: text.slice(0, 48),
      topic: 'Локальный черновик',
      updatedAt: nowLabel(),
      messages: [],
    }
    dialogs.value.unshift(target)
    selectedDialogId.value = newId
  }
  const at = nowLabel()
  target.messages.push({
    id: `u-${Date.now()}-${target.messages.length}`,
    role: 'user',
    text,
    at,
  })
  const reply = buildLocalPreviewReply(text, sources.value)
  target.messages.push({
    id: `a-${Date.now()}-${target.messages.length}`,
    role: 'assistant',
    text: reply.text,
    at,
    grounding: reply.grounding,
    citations: reply.citations,
    objects: [],
  })
  draftPrompt.value = ''
  statusFeedback.value = {
    tone: reply.grounding === 'ungrounded' ? 'warning' : 'info',
    text:
      reply.grounding === 'ungrounded'
        ? 'Сформирован локальный ответ без основания. Запрос не отправлялся модели.'
        : 'Сформирован локальный предпросмотр по демо-источнику. Внешние запросы не выполнялись.',
  }
  appendLog(
    'dialog',
    reply.grounding === 'ungrounded'
      ? `Локальный запрос без подтверждённого источника: «${text.slice(0, 40)}»`
      : `Локальный предпросмотр ответа по источнику: «${text.slice(0, 40)}»`,
    reply.grounding === 'ungrounded' ? 'warning' : 'info',
  )
}

function requestActionConfirm(actionId: string) {
  confirmActionId.value = actionId
}

function closeActionConfirm() {
  confirmActionId.value = null
}

function confirmActionLocally(actionId: string) {
  const act = actions.value.find((a) => a.id === actionId)
  if (!act) return
  act.status = 'confirmed'
  act.lastError = null
  act.updatedAt = nowLabel()
  confirmActionId.value = null
  statusFeedback.value = {
    tone: 'success',
    text: `Действие «${act.title}» подтверждено только в макете. Реальные задачи и сделки не изменены.`,
  }
  appendLog('action', `Подтверждено в макете (без записи в CRM): «${act.title}»`, 'success')
}

function cancelActionLocally(actionId: string) {
  const act = actions.value.find((a) => a.id === actionId)
  if (!act) return
  act.status = 'cancelled'
  act.lastError = null
  act.updatedAt = nowLabel()
  if (confirmActionId.value === actionId) {
    confirmActionId.value = null
  }
  statusFeedback.value = {
    tone: 'warning',
    text: `Действие «${act.title}» отменено локально.`,
  }
  appendLog('action', `Отменено в макете: «${act.title}»`, 'warning')
}

function simulateActionFailure(actionId: string) {
  const act = actions.value.find((a) => a.id === actionId)
  if (!act) return
  act.status = 'failed'
  act.lastError = 'Локальная симуляция сбоя: сервис недоступен — повторите действие.'
  act.updatedAt = nowLabel()
  if (confirmActionId.value === actionId) {
    confirmActionId.value = null
  }
  statusFeedback.value = {
    tone: 'warning',
    text: `Симулирован сбой для «${act.title}». Доступен локальный повтор.`,
  }
  appendLog('action', `Симулирован сбой (проверка повтора): «${act.title}»`, 'warning')
}

function retryActionLocally(actionId: string) {
  const act = actions.value.find((a) => a.id === actionId)
  if (!act) return
  act.attempts += 1
  act.status = 'pending'
  act.lastError = null
  act.updatedAt = nowLabel()
  statusFeedback.value = {
    tone: 'info',
    text: `Действие «${act.title}» возвращено в очередь (попытка #${act.attempts}) для повторного подтверждения.`,
  }
  appendLog(
    'action',
    `Повтор в макете (попытка #${act.attempts}): «${act.title}»`,
    'info',
  )
}

function resetKnowledgeFilters() {
  knowledgeSearch.value = ''
  knowledgeStatusFilter.value = 'all'
  knowledgeScopeFilter.value = 'all'
}
</script>

<template>
  <section class="assistant-proto" data-testid="assistant-prototype-root">
    <FxPageHeader
      title="Помощник"
      subtitle="Диалоги по источникам, управление доступными знаниями и очередь предложенных действий"
    >
      <template #actions>
        <div class="assistant-proto__company-controls">
          <FxTag size="small" :bordered="false" type="info" data-testid="assistant-company-tag">
            <template #icon><FxIcon name="building" :size="13" /></template>
            {{ displayCompanyName }}
          </FxTag>
          <FxSelect
            v-if="props.companyId === undefined && shellCompanyContext.id === null"
            size="small"
            class="assistant-proto__company-select"
            :value="localCompanyId"
            :options="demoCompanyOptions"
            aria-label="Демо-компания"
            data-testid="demo-company-select"
            @update:value="switchDemoCompany"
          />
        </div>
      </template>
    </FxPageHeader>

    <FxAlert
      type="warning"
      class="assistant-proto__banner"
      data-testid="assistant-prototype-banner"
    >
      <strong>{{ ASSISTANT_PROTOTYPE_MARKER_LABEL }}.</strong>
      Запросы не передаются языковой модели, реальные задачи и сделки в CRM не изменяются.
    </FxAlert>

    <FxAlert
      v-if="companyClearedNotice"
      type="info"
      closable
      data-testid="company-cleared-notice"
      @close="companyClearedNotice = null"
    >
      {{ companyClearedNotice }}
    </FxAlert>

    <FxAlert
      v-if="statusFeedback"
      :type="statusFeedback.tone"
      closable
      data-testid="assistant-status-feedback"
      @close="statusFeedback = null"
    >
      {{ statusFeedback.text }}
    </FxAlert>

    <div class="assistant-proto__tabs" role="tablist" aria-label="Разделы помощника">
      <button
        v-for="tab in TABS"
        :key="tab.id"
        type="button"
        role="tab"
        class="assistant-proto__tab"
        :class="{ 'assistant-proto__tab--active': activeTab === tab.id }"
        :aria-selected="activeTab === tab.id"
        :data-testid="`assistant-tab-${tab.id}`"
        @click="activeTab = tab.id"
      >
        <FxIcon :name="tab.icon" :size="16" />
        <span>{{ tab.label }}</span>
        <FxTag
          v-if="tab.id === 'actions' && actionCounts.pending > 0"
          size="small"
          round
          type="warning"
          :bordered="false"
        >
          {{ actionCounts.pending }}
        </FxTag>
      </button>
    </div>

    <!-- TAB 1: DIALOGS -->
    <div
      v-show="activeTab === 'dialogs'"
      role="tabpanel"
      aria-label="Диалоги с помощником"
      class="assistant-proto__dialogs-layout"
      data-testid="assistant-panel-dialogs"
    >
      <aside class="assistant-proto__sidebar">
        <FxSearchInput
          v-model="dialogSearch"
          placeholder="Поиск по диалогам"
          data-testid="dialogs-search-input"
        />
        <div v-if="filteredDialogs.length" class="assistant-proto__dialog-list">
          <button
            v-for="dlg in filteredDialogs"
            :key="dlg.id"
            type="button"
            class="assistant-proto__dialog-item"
            :class="{ 'assistant-proto__dialog-item--active': selectedDialogId === dlg.id }"
            :data-testid="`dialog-item-${dlg.id}`"
            @click="selectedDialogId = dlg.id"
          >
            <div class="assistant-proto__dialog-item-top">
              <strong>{{ dlg.title }}</strong>
              <span class="assistant-proto__meta">{{ dlg.updatedAt }}</span>
            </div>
            <span class="assistant-proto__meta">{{ dlg.topic }} · {{ dlg.messages.length }} сообщ.</span>
            <div
              v-if="dialogBadges(dlg).revoked || dialogBadges(dlg).ungrounded"
              class="assistant-proto__tag-row"
            >
              <FxTag v-if="dialogBadges(dlg).revoked" size="small" type="error" :bordered="false">
                Источник отозван
              </FxTag>
              <FxTag
                v-if="dialogBadges(dlg).ungrounded"
                size="small"
                type="warning"
                :bordered="false"
              >
                Без основания
              </FxTag>
            </div>
          </button>
        </div>
        <FxEmptyState
          v-else
          variant="search"
          title="Диалоги не найдены"
          reset-label="Сбросить поиск"
          @reset="dialogSearch = ''"
        />
      </aside>

      <div class="assistant-proto__conversation-card">
        <template v-if="activeDialog">
          <header class="assistant-proto__conversation-head">
            <div>
              <h2>{{ activeDialog.title }}</h2>
              <p class="assistant-proto__meta">{{ activeDialog.topic }} · {{ displayCompanyName }}</p>
            </div>
            <FxButton size="small" secondary @click="activeTab = 'knowledge'">
              <template #icon><FxIconBox :component="BookOpen" /></template>
              Управление знаниями
            </FxButton>
          </header>

          <div
            class="assistant-proto__messages"
            role="log"
            aria-label="История диалога"
            data-testid="assistant-messages-log"
          >
            <article
              v-for="msg in activeDialog.messages"
              :key="msg.id"
              class="assistant-proto__message"
              :class="`assistant-proto__message--${msg.role}`"
              :data-testid="`dialog-message-${msg.id}`"
            >
              <div class="assistant-proto__message-head">
                <strong>{{ msg.role === 'user' ? 'Вы' : 'Помощник (макет)' }}</strong>
                <span class="assistant-proto__meta">{{ msg.at }}</span>
                <template v-if="msg.role === 'assistant'">
                  <FxTag
                    v-if="evaluateMessageGrounding(msg, sources) === 'grounded'"
                    size="small"
                    type="success"
                    :bordered="false"
                  >
                    По источникам
                  </FxTag>
                  <FxTag
                    v-else-if="evaluateMessageGrounding(msg, sources) === 'has_revoked'"
                    size="small"
                    type="error"
                    :bordered="false"
                  >
                    Источник отозван
                  </FxTag>
                  <FxTag v-else size="small" type="warning" :bordered="false">
                    Ответ без основания
                  </FxTag>
                </template>
              </div>

              <p class="assistant-proto__message-text">{{ msg.text }}</p>

              <FxAlert
                v-if="
                  msg.role === 'assistant' && evaluateMessageGrounding(msg, sources) === 'ungrounded'
                "
                type="warning"
                class="assistant-proto__inline-alert"
                data-testid="ungrounded-warning"
              >
                <FxIconBox :component="AlertTriangle" />
                Ответ без основания: нет подтверждённых источников в доступной базе компании.
              </FxAlert>

              <FxAlert
                v-if="
                  msg.role === 'assistant' && evaluateMessageGrounding(msg, sources) === 'has_revoked'
                "
                type="error"
                class="assistant-proto__inline-alert"
                data-testid="revoked-source-warning"
              >
                <FxIconBox :component="ShieldAlert" />
                Один или несколько источников отозваны. Проверьте актуальные документы перед использованием.
              </FxAlert>

              <div v-if="msg.citations && msg.citations.length" class="assistant-proto__citations">
                <span class="assistant-proto__meta">Источники:</span>
                <button
                  v-for="cit in msg.citations"
                  :key="cit.sourceId"
                  type="button"
                  class="assistant-proto__citation-chip"
                  :class="{
                    'assistant-proto__citation-chip--revoked':
                      resolveCitationStatus(cit, sources) === 'revoked' ||
                      resolveCitationStatus(cit, sources) === 'missing',
                  }"
                  :data-testid="`citation-btn-${cit.sourceId}`"
                  @click="openSourceViewer(cit.sourceId)"
                >
                  <FxIcon name="file" :size="13" />
                  <span>{{ cit.label }}</span>
                  <FxTag
                    v-if="resolveCitationStatus(cit, sources) === 'revoked'"
                    size="small"
                    type="error"
                    :bordered="false"
                  >
                    Отозван
                  </FxTag>
                  <FxTag
                    v-else-if="resolveCitationStatus(cit, sources) === 'stale'"
                    size="small"
                    type="warning"
                    :bordered="false"
                  >
                    Устаревает
                  </FxTag>
                </button>
              </div>

              <div v-if="msg.objects && msg.objects.length" class="assistant-proto__objects">
                <span class="assistant-proto__meta">Связанные объекты (макет):</span>
                <FxTag
                  v-for="obj in msg.objects"
                  :key="obj.id"
                  size="small"
                  :bordered="true"
                >
                  {{ obj.label }}
                </FxTag>
              </div>
            </article>
          </div>
        </template>

        <FxEmptyState
          v-else
          icon="messages"
          title="Диалог не выбран"
          description="Выберите демо-диалог слева или сформируйте локальный запрос ниже."
          data-testid="dialogs-empty-selection"
        />

        <form class="assistant-proto__composer" @submit.prevent="sendLocalPrompt">
          <FxTextField
            v-model:value="draftPrompt"
            type="textarea"
            :autosize="{ minRows: 2, maxRows: 4 }"
            placeholder="Локальный запрос (без отправки модели)…"
            :input-props="{ 'aria-label': 'Локальный запрос помощнику' }"
            data-testid="assistant-prompt-input"
          />
          <div class="assistant-proto__composer-foot">
            <span class="assistant-proto__meta">
              Проверка локально по демо-источникам · 0 вызовов API
            </span>
            <FxButton
              attr-type="submit"
              type="primary"
              :disabled="!draftPrompt.trim()"
              data-testid="assistant-prompt-submit"
            >
              <template #icon><FxIcon name="send" :size="15" /></template>
              Сформировать пример
            </FxButton>
          </div>
        </form>
      </div>
    </div>

    <!-- TAB 2: KNOWLEDGE -->
    <div
      v-show="activeTab === 'knowledge'"
      role="tabpanel"
      aria-label="Источники знаний"
      class="assistant-proto__section"
      data-testid="assistant-panel-knowledge"
    >
      <div class="assistant-proto__filters">
        <FxSearchInput
          v-model="knowledgeSearch"
          placeholder="Поиск по источникам, владельцу или объекту"
          data-testid="knowledge-search-input"
        />
        <FxSelect
          v-model:value="knowledgeStatusFilter"
          :options="statusFilterOptions"
          aria-label="Статус актуальности"
          class="assistant-proto__select"
        />
        <FxSelect
          v-model:value="knowledgeScopeFilter"
          :options="scopeFilterOptions"
          aria-label="Область доступа"
          class="assistant-proto__select"
        />
      </div>

      <div v-if="filteredSources.length" class="assistant-proto__grid">
        <FxCard
          v-for="src in filteredSources"
          :key="src.id"
          size="small"
          class="assistant-proto__card"
          :class="{ 'assistant-proto__card--revoked': src.status === 'revoked' }"
          :data-testid="`source-card-${src.id}`"
        >
          <div class="assistant-proto__card-head">
            <div>
              <strong>{{ src.title }}</strong>
              <p class="assistant-proto__meta">{{ src.typeLabel }} · {{ src.objectRef }}</p>
            </div>
            <FxTag
              size="small"
              :bordered="false"
              :type="KNOWLEDGE_STATUS_TAG_TYPES[src.status]"
              :data-testid="`source-status-${src.id}`"
            >
              {{ KNOWLEDGE_STATUS_LABELS[src.status] }}
            </FxTag>
          </div>

          <dl class="assistant-proto__kv">
            <div>
              <dt>Область</dt>
              <dd>{{ src.scopeLabel }}</dd>
            </div>
            <div>
              <dt>Доступ</dt>
              <dd>{{ src.accessGroup }}</dd>
            </div>
            <div>
              <dt>Владелец</dt>
              <dd>{{ src.owner }}</dd>
            </div>
            <div>
              <dt>Обновлено</dt>
              <dd>{{ src.updatedAt }}</dd>
            </div>
          </dl>

          <p v-if="src.status === 'revoked'" class="assistant-proto__revoked-note">
            <FxIconBox :component="Ban" />
            Содержимое скрыто: доступ к источнику отозван в макете.
          </p>
          <p v-else class="assistant-proto__excerpt">{{ src.excerpt }}</p>

          <div class="assistant-proto__card-actions">
            <FxButton
              size="small"
              secondary
              :data-testid="`open-source-${src.id}`"
              @click="openSourceViewer(src.id)"
            >
              Открыть карточку
            </FxButton>
            <FxButton
              size="small"
              :type="src.status === 'revoked' ? 'success' : 'warning'"
              secondary
              :data-testid="`toggle-revoke-${src.id}`"
              @click="toggleSourceRevoke(src.id)"
            >
              {{ src.status === 'revoked' ? 'Восстановить' : 'Отозвать доступ' }}
            </FxButton>
          </div>
        </FxCard>
      </div>

      <FxEmptyState
        v-else
        variant="search"
        title="Источники не найдены"
        description="Измените условия поиска или сбросьте фильтры."
        reset-label="Сбросить фильтры"
        @reset="resetKnowledgeFilters"
      />
    </div>

    <!-- TAB 3: ACTIONS -->
    <div
      v-show="activeTab === 'actions'"
      role="tabpanel"
      aria-label="Предложенные действия"
      class="assistant-proto__section"
      data-testid="assistant-panel-actions"
    >
      <div class="assistant-proto__summary-bar">
        <div class="assistant-proto__summary-chip">
          <span class="assistant-proto__meta">Ожидают</span>
          <strong data-testid="actions-count-pending">{{ actionCounts.pending }}</strong>
        </div>
        <div class="assistant-proto__summary-chip">
          <span class="assistant-proto__meta">Подтверждено в макете</span>
          <strong data-testid="actions-count-confirmed">{{ actionCounts.confirmed }}</strong>
        </div>
        <div class="assistant-proto__summary-chip">
          <span class="assistant-proto__meta">Отменено</span>
          <strong data-testid="actions-count-cancelled">{{ actionCounts.cancelled }}</strong>
        </div>
        <div class="assistant-proto__summary-chip">
          <span class="assistant-proto__meta">Сбой (нужен повтор)</span>
          <strong data-testid="actions-count-failed">{{ actionCounts.failed }}</strong>
        </div>
        <FxSelect
          v-model:value="actionStatusFilter"
          :options="actionFilterOptions"
          aria-label="Фильтр по статусу действий"
          class="assistant-proto__select"
        />
      </div>

      <div v-if="filteredActions.length" class="assistant-proto__actions-list">
        <FxCard
          v-for="act in filteredActions"
          :key="act.id"
          size="small"
          class="assistant-proto__action-card"
          :data-testid="`action-card-${act.id}`"
        >
          <div class="assistant-proto__card-head">
            <div>
              <strong>{{ act.title }}</strong>
              <p class="assistant-proto__meta">
                {{ act.kindLabel }} · {{ act.targetLabel }} · Попытка #{{ act.attempts }}
              </p>
            </div>
            <FxTag
              size="small"
              :bordered="false"
              :type="ACTION_STATUS_TAG_TYPES[act.status]"
              :data-testid="`action-status-${act.id}`"
            >
              {{ ACTION_STATUS_LABELS[act.status] }}
            </FxTag>
          </div>

          <dl class="assistant-proto__kv">
            <div>
              <dt>Получатель</dt>
              <dd>{{ act.recipient }}</dd>
            </div>
            <div>
              <dt>Обновлено</dt>
              <dd>{{ act.updatedAt }}</dd>
            </div>
          </dl>

          <div class="assistant-proto__impact">
            <strong>Сводка последствий:</strong>
            <span>{{ act.impactSummary }}</span>
          </div>

          <FxAlert
            v-if="act.sourceId && getSourceById(act.sourceId)?.status === 'revoked'"
            type="error"
            class="assistant-proto__inline-alert"
          >
            <FxIconBox :component="ShieldAlert" />
            Основание «{{ getSourceById(act.sourceId)?.title }}» отозвано.
          </FxAlert>

          <FxAlert
            v-if="act.status === 'failed' && act.lastError"
            type="error"
            class="assistant-proto__inline-alert"
            :data-testid="`action-error-${act.id}`"
          >
            {{ act.lastError }}
          </FxAlert>

          <div class="assistant-proto__diff-wrap">
            <table class="assistant-proto__diff-table">
              <thead>
                <tr>
                  <th>Поле</th>
                  <th>До</th>
                  <th>После (макет)</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in act.diffs" :key="row.field">
                  <td>{{ row.field }}</td>
                  <td class="assistant-proto__diff-before">{{ row.before }}</td>
                  <td class="assistant-proto__diff-after">{{ row.after }}</td>
                </tr>
              </tbody>
            </table>
          </div>

          <div class="assistant-proto__card-actions">
            <template v-if="act.status === 'pending'">
              <FxButton
                size="small"
                type="primary"
                :data-testid="`action-confirm-open-${act.id}`"
                @click="requestActionConfirm(act.id)"
              >
                <template #icon><FxIcon name="check" :size="14" /></template>
                Подтвердить…
              </FxButton>
              <FxButton
                size="small"
                secondary
                :data-testid="`action-simulate-fail-${act.id}`"
                @click="simulateActionFailure(act.id)"
              >
                Симулировать сбой
              </FxButton>
              <FxButton
                size="small"
                quaternary
                :data-testid="`action-cancel-${act.id}`"
                @click="cancelActionLocally(act.id)"
              >
                Отменить
              </FxButton>
            </template>

            <template v-else-if="act.status === 'failed' || act.status === 'cancelled'">
              <FxButton
                size="small"
                type="primary"
                secondary
                :data-testid="`action-retry-${act.id}`"
                @click="retryActionLocally(act.id)"
              >
                <template #icon><FxIconBox :component="RefreshCw" /></template>
                Повторить
              </FxButton>
            </template>

            <template v-else-if="act.status === 'confirmed'">
              <FxButton
                size="small"
                secondary
                :data-testid="`action-cancel-${act.id}`"
                @click="cancelActionLocally(act.id)"
              >
                Отменить в макете
              </FxButton>
            </template>

            <FxButton
              v-if="act.sourceId"
              size="small"
              quaternary
              @click="openSourceViewer(act.sourceId)"
            >
              Источник
            </FxButton>
          </div>
        </FxCard>
      </div>

      <FxEmptyState
        v-else
        variant="search"
        title="Действия не найдены"
        reset-label="Показать все"
        @reset="actionStatusFilter = 'all'"
      />
    </div>

    <!-- Local Audit Log -->
    <FxCard size="small" class="assistant-proto__log" data-testid="assistant-local-log">
      <div class="assistant-proto__card-head">
        <strong>Локальный журнал макета</strong>
        <FxButton
          v-if="localLog.length"
          size="small"
          quaternary
          @click="localLog = []"
        >
          Очистить
        </FxButton>
      </div>
      <p v-if="!localLog.length" class="assistant-proto__meta">
        События этой сессии появятся здесь (локально, без сохранения на сервер).
      </p>
      <ul v-else class="assistant-proto__log-list">
        <li v-for="entry in localLog" :key="entry.id" class="assistant-proto__log-item">
          <span class="assistant-proto__meta">{{ entry.at }}</span>
          <span>{{ entry.message }}</span>
        </li>
      </ul>
    </FxCard>

    <!-- Source Viewer Drawer (separate screen on mobile with return to answer) -->
    <FxDrawer
      :show="openedSource !== null"
      placement="right"
      :width="420"
      data-testid="source-viewer-drawer"
      @update:show="(v: boolean) => !v && closeSourceViewer()"
    >
      <FxDrawerContent v-if="openedSource" :title="openedSource.title" closable>
        <div class="assistant-proto__drawer-body">
          <div class="assistant-proto__tag-row">
            <FxTag size="small" :type="KNOWLEDGE_STATUS_TAG_TYPES[openedSource.status]" :bordered="false">
              {{ KNOWLEDGE_STATUS_LABELS[openedSource.status] }}
            </FxTag>
            <FxTag size="small" :bordered="false">{{ openedSource.scopeLabel }}</FxTag>
            <FxTag size="small" :bordered="true">{{ openedSource.objectRef }}</FxTag>
          </div>

          <dl class="assistant-proto__kv">
            <div>
              <dt>Владелец</dt>
              <dd>{{ openedSource.owner }}</dd>
            </div>
            <div>
              <dt>Доступ</dt>
              <dd>{{ openedSource.accessGroup }}</dd>
            </div>
            <div>
              <dt>Обновлено</dt>
              <dd>{{ openedSource.updatedAt }}</dd>
            </div>
          </dl>

          <FxAlert
            v-if="openedSource.status === 'revoked'"
            type="error"
            data-testid="drawer-revoked-alert"
          >
            Содержимое скрыто: доступ к источнику отозван. Используйте актуальный регламент компании.
          </FxAlert>
          <div v-else class="assistant-proto__drawer-excerpt" data-testid="drawer-source-excerpt">
            <strong>Фрагмент источника (демо):</strong>
            <p>{{ openedSource.excerpt }}</p>
          </div>

          <div class="assistant-proto__drawer-actions">
            <FxButton
              secondary
              :type="openedSource.status === 'revoked' ? 'success' : 'warning'"
              @click="toggleSourceRevoke(openedSource.id)"
            >
              {{ openedSource.status === 'revoked' ? 'Восстановить в макете' : 'Отозвать в макете' }}
            </FxButton>
            <FxButton type="primary" data-testid="drawer-back-btn" @click="closeSourceViewer">
              <template #icon><FxIcon name="back" :size="15" /></template>
              Вернуться к ответу
            </FxButton>
          </div>
        </div>
      </FxDrawerContent>
    </FxDrawer>

    <!-- Action Confirmation Modal (explicit impact summary before any command) -->
    <FxModal
      :show="confirmAction !== null"
      preset="card"
      :title="confirmAction ? `Подтверждение: ${confirmAction.title}` : 'Подтверждение'"
      style="max-width: 560px; width: calc(100% - 24px)"
      data-testid="action-confirm-modal"
      @update:show="(v: boolean) => !v && closeActionConfirm()"
    >
      <div v-if="confirmAction" class="assistant-proto__modal-body">
        <FxAlert type="warning">
          <strong>Макет:</strong> реальные задачи и сделки в CRM не будут изменены.
        </FxAlert>

        <div class="assistant-proto__impact">
          <FxIconBox :component="ArrowRightLeft" />
          <div>
            <strong>Сводка последствий</strong>
            <p>{{ confirmAction.impactSummary }}</p>
          </div>
        </div>

        <dl class="assistant-proto__kv">
          <div>
            <dt>Объект</dt>
            <dd>{{ confirmAction.targetLabel }}</dd>
          </div>
          <div>
            <dt>Получатель</dt>
            <dd>{{ confirmAction.recipient }}</dd>
          </div>
        </dl>

        <FxAlert v-if="confirmActionSource?.status === 'revoked'" type="error">
          Внимание: связанный источник «{{ confirmActionSource.title }}» отозван.
        </FxAlert>

        <table class="assistant-proto__diff-table">
          <thead>
            <tr>
              <th>Поле</th>
              <th>До</th>
              <th>После</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="row in confirmAction.diffs" :key="row.field">
              <td>{{ row.field }}</td>
              <td class="assistant-proto__diff-before">{{ row.before }}</td>
              <td class="assistant-proto__diff-after">{{ row.after }}</td>
            </tr>
          </tbody>
        </table>

        <div class="assistant-proto__modal-actions">
          <FxButton secondary @click="closeActionConfirm">Закрыть</FxButton>
          <FxButton
            type="primary"
            :data-testid="`action-confirm-submit-${confirmAction.id}`"
            @click="confirmActionLocally(confirmAction.id)"
          >
            Подтвердить в макете
          </FxButton>
        </div>
      </div>
    </FxModal>
  </section>
</template>

<style scoped>
.assistant-proto {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
  min-width: 0;
  max-width: 1280px;
}

.assistant-proto__company-controls {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}

.assistant-proto__company-select {
  min-width: 210px;
}

.assistant-proto__banner {
  border-color: var(--color-border-strong);
}

.assistant-proto__tabs {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
  border-bottom: 1px solid var(--color-border);
  padding-bottom: var(--spacing-xs);
}

.assistant-proto__tab {
  display: inline-flex;
  align-items: center;
  gap: var(--spacing-xs);
  padding: var(--spacing-xs) var(--spacing-sm);
  border: 1px solid transparent;
  border-radius: var(--radius-md);
  background: transparent;
  color: var(--color-text-muted);
  font: inherit;
  font-weight: 500;
  cursor: pointer;
}

.assistant-proto__tab:hover {
  background: var(--color-bg-subtle);
  color: var(--color-text);
}

.assistant-proto__tab:focus-visible {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: 2px;
}

.assistant-proto__tab--active {
  background: color-mix(in srgb, var(--color-action-primary) 12%, transparent);
  color: var(--color-action-primary);
  border-color: color-mix(in srgb, var(--color-action-primary) 30%, transparent);
}

.assistant-proto__dialogs-layout {
  display: grid;
  grid-template-columns: minmax(260px, 320px) minmax(0, 1fr);
  gap: var(--spacing-md);
  align-items: start;
}

.assistant-proto__sidebar {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  min-width: 0;
}

.assistant-proto__dialog-list {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
}

.assistant-proto__dialog-item {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-2xs);
  padding: var(--spacing-sm);
  text-align: left;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font: inherit;
  cursor: pointer;
}

.assistant-proto__dialog-item:hover {
  border-color: var(--color-border-strong);
}

.assistant-proto__dialog-item--active {
  border-color: var(--color-action-primary);
  box-shadow: var(--shadow-sm);
  background: color-mix(in srgb, var(--color-action-primary) 6%, var(--color-bg-elevated));
}

.assistant-proto__dialog-item-top {
  display: flex;
  justify-content: space-between;
  gap: var(--spacing-xs);
  align-items: baseline;
}

.assistant-proto__conversation-card {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  padding: var(--spacing-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  min-width: 0;
}

.assistant-proto__conversation-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: var(--spacing-sm);
  padding-bottom: var(--spacing-xs);
  border-bottom: 1px solid var(--color-border);
}

.assistant-proto__conversation-head h2 {
  margin: 0;
  font-size: 16px;
}

.assistant-proto__messages {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.assistant-proto__message {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding: var(--spacing-sm);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  border: 1px solid var(--color-border);
  overflow-wrap: anywhere;
}

.assistant-proto__message--user {
  margin-left: 10%;
  background: color-mix(in srgb, var(--color-action-primary) 10%, var(--color-bg-elevated));
}

.assistant-proto__message-head {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}

.assistant-proto__message-text {
  margin: 0;
  line-height: 1.5;
}

.assistant-proto__inline-alert {
  margin-top: var(--spacing-2xs);
}

.assistant-proto__citations,
.assistant-proto__objects,
.assistant-proto__tag-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-xs);
}

.assistant-proto__citation-chip {
  display: inline-flex;
  align-items: center;
  gap: var(--spacing-2xs);
  padding: 4px 8px;
  border: 1px solid var(--color-border-strong);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  color: var(--color-text);
  font: inherit;
  font-size: 12px;
  cursor: pointer;
}

.assistant-proto__citation-chip:hover {
  border-color: var(--color-action-primary);
}

.assistant-proto__citation-chip--revoked {
  border-style: dashed;
}

.assistant-proto__composer {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding-top: var(--spacing-sm);
  border-top: 1px solid var(--color-border);
}

.assistant-proto__composer-foot {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: center;
  gap: var(--spacing-xs);
}

.assistant-proto__section {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-md);
}

.assistant-proto__filters {
  display: grid;
  grid-template-columns: minmax(220px, 1fr) 190px 190px;
  gap: var(--spacing-xs);
}

.assistant-proto__select {
  min-width: 180px;
}

.assistant-proto__grid {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(300px, 1fr));
  gap: var(--spacing-sm);
}

.assistant-proto__actions-list {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.assistant-proto__card--revoked {
  border-style: dashed;
}

.assistant-proto__card-head {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: var(--spacing-xs);
  margin-bottom: var(--spacing-xs);
}

.assistant-proto__kv {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(120px, 1fr));
  gap: var(--spacing-xs);
  margin: var(--spacing-xs) 0;
}

.assistant-proto__kv dt {
  font-size: 11px;
  color: var(--color-text-muted);
}

.assistant-proto__kv dd {
  margin: 0;
  font-size: 13px;
}

.assistant-proto__excerpt {
  margin: var(--spacing-xs) 0;
  font-size: 13px;
  color: var(--color-text-muted);
  line-height: 1.45;
}

.assistant-proto__revoked-note {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
  margin: var(--spacing-xs) 0;
  font-size: 13px;
  color: var(--color-text);
  padding: var(--spacing-xs);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
}

.assistant-proto__card-actions {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
  margin-top: var(--spacing-sm);
}

.assistant-proto__summary-bar {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--spacing-sm);
}

.assistant-proto__summary-chip {
  display: flex;
  flex-direction: column;
  padding: var(--spacing-xs) var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-elevated);
  min-width: 120px;
}

.assistant-proto__impact {
  display: flex;
  gap: var(--spacing-xs);
  padding: var(--spacing-xs) var(--spacing-sm);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  font-size: 13px;
  margin: var(--spacing-xs) 0;
}

.assistant-proto__impact p {
  margin: 2px 0 0;
}

.assistant-proto__diff-wrap {
  overflow-x: auto;
  margin-top: var(--spacing-xs);
}

.assistant-proto__diff-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;
}

.assistant-proto__diff-table th,
.assistant-proto__diff-table td {
  text-align: left;
  padding: 6px 8px;
  border-bottom: 1px solid var(--color-border);
}

.assistant-proto__diff-before {
  color: var(--color-text-muted);
}

.assistant-proto__diff-after {
  font-weight: 500;
}

.assistant-proto__log-list {
  margin: var(--spacing-xs) 0 0;
  padding: 0;
  list-style: none;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.assistant-proto__log-item {
  display: flex;
  flex-wrap: wrap;
  gap: var(--spacing-xs);
  font-size: 13px;
}

.assistant-proto__drawer-body,
.assistant-proto__modal-body {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
}

.assistant-proto__drawer-excerpt {
  padding: var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  line-height: 1.5;
}

.assistant-proto__drawer-excerpt p {
  margin: var(--spacing-2xs) 0 0;
}

.assistant-proto__drawer-actions,
.assistant-proto__modal-actions {
  display: flex;
  flex-wrap: wrap;
  justify-content: flex-end;
  gap: var(--spacing-xs);
  margin-top: var(--spacing-xs);
}

.assistant-proto__meta {
  margin: 0;
  font-size: 12px;
  color: var(--color-text-muted);
}

@media (max-width: 900px) {
  .assistant-proto__dialogs-layout {
    grid-template-columns: 1fr;
  }

  .assistant-proto__filters {
    grid-template-columns: 1fr;
  }

  .assistant-proto__message--user {
    margin-left: 0;
  }
}

@media (max-width: 767px), (pointer: coarse) {
  .assistant-proto__tab,
  .assistant-proto__citation-chip {
    min-height: var(--layout-touch-target);
  }
}
</style>
