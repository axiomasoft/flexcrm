<script lang="ts">
export type AutomationTab = 'processes' | 'automation'

export type ProcessInstanceStatus = 'in_progress' | 'missing_assignee' | 'completed'
export type ProcessStepStatus = 'done' | 'current' | 'pending' | 'blocked_missing_assignee' | 'blocked_integration'

export type RuleStatus = 'active' | 'paused' | 'warning' | 'blocked'
export type RuleScope = 'deals' | 'processes' | 'requests' | 'documents'
export type RuleTriggerEvent = 'deal_stage_changed' | 'request_created' | 'process_step_overdue'
export type RuleActionType = 'set_owner' | 'create_task' | 'assign_role' | 'send_integration'
export type DealStageFilter = 'any' | 'negotiation' | 'proposal' | 'closed_won'
export type RequestChannelFilter = 'any' | 'web_form' | 'email'
export type ProposalStatus = 'pending' | 'confirmed' | 'cancelled'

export const AUTOMATION_PROTOTYPE_BANNER =
  'Макет · демо-данные / не запускает реальные процессы'

export const AUTOMATION_SCOPE_LABELS: Readonly<Record<RuleScope, string>> = {
  deals: 'Сделки',
  processes: 'Процессы',
  requests: 'Обращения',
  documents: 'Документы',
}

export const RULE_STATUS_LABELS: Readonly<Record<RuleStatus, string>> = {
  active: 'Активно',
  paused: 'На паузе',
  warning: 'Нужна настройка',
  blocked: 'Интеграция недоступна',
}

export const RULE_EVENT_LABELS: Readonly<Record<RuleTriggerEvent, string>> = {
  deal_stage_changed: 'Сменился этап сделки',
  request_created: 'Создано обращение',
  process_step_overdue: 'Просрочен этап процесса',
}

export const RULE_ACTION_LABELS: Readonly<Record<RuleActionType, string>> = {
  set_owner: 'Назначить ответственный отдел',
  create_task: 'Создать задачу',
  assign_role: 'Назначить по роли',
  send_integration: 'Отправить во внешнюю систему',
}

export const PROCESS_STATUS_LABELS: Readonly<Record<ProcessInstanceStatus, string>> = {
  in_progress: 'В работе',
  missing_assignee: 'Нет исполнителя',
  completed: 'Завершён',
}

export const PROCESS_STEP_STATUS_LABELS: Readonly<Record<ProcessStepStatus, string>> = {
  done: 'Выполнено',
  current: 'Текущий этап',
  pending: 'Ожидает',
  blocked_missing_assignee: 'Нет исполнителя',
  blocked_integration: 'Интеграция недоступна',
}

export const DEAL_STAGE_LABELS: Readonly<Record<DealStageFilter, string>> = {
  any: 'Любой этап',
  negotiation: 'Переговоры',
  proposal: 'Коммерческое предложение',
  closed_won: 'Успешно закрыта',
}

export const REQUEST_CHANNEL_LABELS: Readonly<Record<RequestChannelFilter, string>> = {
  any: 'Любой канал',
  web_form: 'Веб-форма',
  email: 'Электронная почта',
}

export interface ProcessTemplateStep {
  readonly id: string
  readonly title: string
  readonly role: string
  readonly slaLabel: string
  readonly integrationName?: string
  readonly integrationAvailable?: boolean
}

export interface ProcessTemplate {
  readonly id: string
  readonly title: string
  readonly owner: string
  readonly scope: RuleScope
  readonly description: string
  readonly steps: readonly ProcessTemplateStep[]
}

export interface ProcessInstanceStep {
  readonly id: string
  readonly title: string
  readonly role: string
  readonly slaLabel: string
  assignee: string | null
  status: ProcessStepStatus
  note?: string
  readonly integrationName?: string
  readonly integrationAvailable?: boolean
}

export interface ProcessLogEntry {
  readonly id: string
  readonly timestamp: string
  readonly actor: string
  readonly message: string
  readonly kind: 'system' | 'action' | 'simulation' | 'warning'
}

export interface ProcessInstance {
  readonly id: string
  readonly templateId: string
  readonly title: string
  readonly documentRef: string
  readonly owner: string
  status: ProcessInstanceStatus
  steps: ProcessInstanceStep[]
  log: ProcessLogEntry[]
}

export interface RuleCondition {
  stage: DealStageFilter
  minAmountRub: number
  channel: RequestChannelFilter
  requireContract: boolean
}

export interface RuleAction {
  type: RuleActionType
  targetValue: string
  assignee: string | null
  integrationName?: string
  integrationAvailable?: boolean
}

export interface AutomationRule {
  readonly id: string
  title: string
  description: string
  scope: RuleScope
  owner: string
  status: RuleStatus
  priority: number
  event: RuleTriggerEvent
  condition: RuleCondition
  action: RuleAction
}

export interface SampleEvent {
  readonly id: string
  readonly title: string
  readonly description: string
  readonly event: RuleTriggerEvent
  readonly stage: Exclude<DealStageFilter, 'any'>
  readonly amountRub: number
  readonly channel: Exclude<RequestChannelFilter, 'any'>
  readonly hasContract: boolean
  readonly documentRef: string
}

export interface RuleEvaluationItem {
  readonly rule: AutomationRule
  readonly matched: boolean
  readonly skipReason?: string
  readonly conditionSummary: readonly string[]
  readonly effectSummary: string
  readonly missingAssignee: boolean
  readonly unavailableIntegration: boolean
}

export interface RuleConflict {
  readonly id: string
  readonly targetField: string
  readonly targetLabel: string
  readonly ruleIds: readonly string[]
  readonly ruleTitles: readonly string[]
  readonly values: readonly string[]
  readonly message: string
}

export interface DryRunResult {
  readonly sampleId: string
  readonly sampleTitle: string
  readonly evaluations: readonly RuleEvaluationItem[]
  readonly matchedRules: readonly RuleEvaluationItem[]
  readonly skippedRules: readonly RuleEvaluationItem[]
  readonly conflicts: readonly RuleConflict[]
  readonly missingAssigneeRules: readonly AutomationRule[]
  readonly unavailableIntegrations: readonly AutomationRule[]
  readonly hasBlockers: boolean
  readonly blockerSummary: readonly string[]
}

export interface SimulationLogEntry {
  readonly id: string
  readonly timestamp: string
  readonly target: 'process' | 'automation'
  readonly status: 'preview' | 'confirmed' | 'cancelled' | 'retried' | 'edited' | 'blocked'
  readonly title: string
  readonly detail: string
  readonly attempt: number
}

export interface ProcessProposal {
  readonly id: string
  readonly instanceId: string
  readonly stepId: string
  readonly stepTitle: string
  readonly nextStepTitle: string | null
  readonly status: ProposalStatus
  readonly attempt: number
  readonly blockedReason: string | null
  readonly summary: string
}

export interface AutomationProposal {
  readonly id: string
  readonly sampleId: string
  readonly sampleTitle: string
  readonly status: ProposalStatus
  readonly attempt: number
  readonly dryRun: DryRunResult
  readonly canConfirm: boolean
  readonly blockedReasons: readonly string[]
}

export function createInitialProcessTemplates(): ProcessTemplate[] {
  return [
    {
      id: 'tpl-contract-approval',
      title: 'Согласование договора поставки',
      owner: 'Юридический отдел',
      scope: 'documents',
      description:
        'Последовательное согласование договора между юристом, финансовым контролёром и директором.',
      steps: [
        { id: 's1', title: 'Проверка заявки', role: 'Менеджер сделки', slaLabel: 'до 2 ч' },
        { id: 's2', title: 'Юридическая экспертиза', role: 'Юрист', slaLabel: 'до 1 д' },
        { id: 's3', title: 'Финансовый контроль', role: 'Финконтролёр', slaLabel: 'до 4 ч' },
        { id: 's4', title: 'Подписание директором', role: 'Директор', slaLabel: 'до 1 д' },
      ],
    },
    {
      id: 'tpl-procurement',
      title: 'Закупка оборудования',
      owner: 'Отдел снабжения',
      scope: 'processes',
      description:
        'Маршрут внутренней закупки с проверкой бюджета и передачей платёжки в 1С:ERP.',
      steps: [
        { id: 'p1', title: 'Инициация заявки', role: 'Инициатор', slaLabel: '—' },
        { id: 'p2', title: 'Проверка бюджета', role: 'Финансовый аналитик', slaLabel: 'до 1 д' },
        { id: 'p3', title: 'Выбор поставщика', role: 'Закупщик', slaLabel: 'до 2 д' },
        {
          id: 'p4',
          title: 'Выгрузка платежа в 1С:ERP',
          role: 'Бухгалтерия',
          slaLabel: 'авто',
          integrationName: '1С:ERP',
          integrationAvailable: false,
        },
      ],
    },
    {
      id: 'tpl-access-request',
      title: 'Выдача доступа к CRM',
      owner: 'ИТ-поддержка',
      scope: 'requests',
      description: 'Стандартная проверка роли и настройка прав доступа для нового сотрудника.',
      steps: [
        { id: 'a1', title: 'Проверка роли', role: 'ИТ-администратор', slaLabel: 'до 2 ч' },
        { id: 'a2', title: 'Подтверждение руководителя', role: 'Руководитель отдела', slaLabel: 'до 4 ч' },
        { id: 'a3', title: 'Настройка прав', role: 'ИТ-администратор', slaLabel: 'до 1 ч' },
      ],
    },
  ]
}

export function createInitialProcessInstances(): ProcessInstance[] {
  return [
    {
      id: 'inst-deal-412',
      templateId: 'tpl-contract-approval',
      title: 'Договор №Д-412 · ООО «Северный вектор»',
      documentRef: 'DOC-412',
      owner: 'Анна Смирнова',
      status: 'in_progress',
      steps: [
        {
          id: 's1',
          title: 'Проверка заявки',
          role: 'Менеджер сделки',
          slaLabel: 'до 2 ч',
          assignee: 'Анна Смирнова',
          status: 'done',
          note: 'Реквизиты и спецификация проверены',
        },
        {
          id: 's2',
          title: 'Юридическая экспертиза',
          role: 'Юрист',
          slaLabel: 'до 1 д',
          assignee: 'Игорь Волков',
          status: 'current',
          note: 'Ожидается виза по разделу ответственности',
        },
        {
          id: 's3',
          title: 'Финансовый контроль',
          role: 'Финконтролёр',
          slaLabel: 'до 4 ч',
          assignee: 'Елена Кузнецова',
          status: 'pending',
        },
        {
          id: 's4',
          title: 'Подписание директором',
          role: 'Директор',
          slaLabel: 'до 1 д',
          assignee: 'Сергей Николаев',
          status: 'pending',
        },
      ],
      log: [
        {
          id: 'l1',
          timestamp: '10:05',
          actor: 'Анна Смирнова',
          message: 'Создан экземпляр по шаблону «Согласование договора поставки»',
          kind: 'system',
        },
        {
          id: 'l2',
          timestamp: '10:42',
          actor: 'Анна Смирнова',
          message: 'Этап «Проверка заявки» завершён',
          kind: 'action',
        },
        {
          id: 'l3',
          timestamp: '10:43',
          actor: 'Система (демо)',
          message: 'Передано на этап «Юридическая экспертиза» → ожидаемый исполнитель Игорь Волков',
          kind: 'system',
        },
      ],
    },
    {
      id: 'inst-proc-88',
      templateId: 'tpl-procurement',
      title: 'Закупка №З-88 · Ноутбуки для отдела продаж',
      documentRef: 'PROC-88',
      owner: 'Марина Орлова',
      status: 'missing_assignee',
      steps: [
        {
          id: 'p1',
          title: 'Инициация заявки',
          role: 'Инициатор',
          slaLabel: '—',
          assignee: 'Марина Орлова',
          status: 'done',
        },
        {
          id: 'p2',
          title: 'Проверка бюджета',
          role: 'Финансовый аналитик',
          slaLabel: 'до 1 д',
          assignee: null,
          status: 'blocked_missing_assignee',
          note: 'Исполнитель по роли «Финансовый аналитик» не назначен',
        },
        {
          id: 'p3',
          title: 'Выбор поставщика',
          role: 'Закупщик',
          slaLabel: 'до 2 д',
          assignee: 'Олег Петров',
          status: 'pending',
        },
        {
          id: 'p4',
          title: 'Выгрузка платежа в 1С:ERP',
          role: 'Бухгалтерия',
          slaLabel: 'авто',
          assignee: null,
          status: 'blocked_integration',
          note: 'Интеграция 1С:ERP не подключена в этом макете',
          integrationName: '1С:ERP',
          integrationAvailable: false,
        },
      ],
      log: [
        {
          id: 'l10',
          timestamp: '09:15',
          actor: 'Марина Орлова',
          message: 'Создан экземпляр по шаблону «Закупка оборудования»',
          kind: 'system',
        },
        {
          id: 'l11',
          timestamp: '09:18',
          actor: 'Система (демо)',
          message: 'Остановка на этапе «Проверка бюджета»: отсутствует исполнитель',
          kind: 'warning',
        },
      ],
    },
    {
      id: 'inst-access-204',
      templateId: 'tpl-access-request',
      title: 'Доступ к аналитике · Д. Соколов',
      documentRef: 'ACC-204',
      owner: 'Павел Морозов',
      status: 'completed',
      steps: [
        {
          id: 'a1',
          title: 'Проверка роли',
          role: 'ИТ-администратор',
          slaLabel: 'до 2 ч',
          assignee: 'Павел Морозов',
          status: 'done',
        },
        {
          id: 'a2',
          title: 'Подтверждение руководителя',
          role: 'Руководитель отдела',
          slaLabel: 'до 4 ч',
          assignee: 'Дмитрий Лебедев',
          status: 'done',
        },
        {
          id: 'a3',
          title: 'Настройка прав',
          role: 'ИТ-администратор',
          slaLabel: 'до 1 ч',
          assignee: 'Павел Морозов',
          status: 'done',
        },
      ],
      log: [
        {
          id: 'l20',
          timestamp: 'Вчера',
          actor: 'Система (демо)',
          message: 'Маршрут успешно завершён за 3 ч 10 мин',
          kind: 'action',
        },
      ],
    },
  ]
}

export function createInitialAutomationRules(): AutomationRule[] {
  return [
    {
      id: 'rule-hot-deal-task',
      title: 'Назначить VIP-отдел по горячей сделке',
      description: 'Передаёт сделки от 500 000 ₽ на этапе переговоров команде VIP-сопровождения.',
      scope: 'deals',
      owner: 'Анна Смирнова',
      status: 'active',
      priority: 10,
      event: 'deal_stage_changed',
      condition: {
        stage: 'negotiation',
        minAmountRub: 500000,
        channel: 'any',
        requireContract: false,
      },
      action: {
        type: 'set_owner',
        targetValue: 'VIP-отдел',
        assignee: 'Анна Смирнова',
      },
    },
    {
      id: 'rule-conflict-auto-assign',
      title: 'Передать крупную сделку в корпоративный отдел',
      description: 'Конфликтует с VIP-правилом на сделках от 500 000 ₽ в переговорах.',
      scope: 'deals',
      owner: 'Дмитрий Лебедев',
      status: 'active',
      priority: 20,
      event: 'deal_stage_changed',
      condition: {
        stage: 'negotiation',
        minAmountRub: 300000,
        channel: 'any',
        requireContract: false,
      },
      action: {
        type: 'set_owner',
        targetValue: 'Корпоративные продажи',
        assignee: 'Дмитрий Лебедев',
      },
    },
    {
      id: 'rule-approval-notify',
      title: 'Создать задачу на подготовку договора',
      description: 'Для сделок с приложенным договором создаёт задачу юристу.',
      scope: 'processes',
      owner: 'Игорь Волков',
      status: 'active',
      priority: 30,
      event: 'deal_stage_changed',
      condition: {
        stage: 'negotiation',
        minAmountRub: 0,
        channel: 'any',
        requireContract: true,
      },
      action: {
        type: 'create_task',
        targetValue: 'Подготовить договор к согласованию',
        assignee: 'Игорь Волков',
      },
    },
    {
      id: 'rule-missing-assignee',
      title: 'Назначить дежурного по новой заявке',
      description: 'Пример правила с незаполненным исполнителем.',
      scope: 'requests',
      owner: 'Марина Орлова',
      status: 'warning',
      priority: 15,
      event: 'request_created',
      condition: {
        stage: 'any',
        minAmountRub: 0,
        channel: 'web_form',
        requireContract: false,
      },
      action: {
        type: 'assign_role',
        targetValue: 'Дежурный менеджер',
        assignee: null,
      },
    },
    {
      id: 'rule-erp-sync',
      title: 'Выгрузить счёт в 1С:Бухгалтерия',
      description: 'Требует внешнюю интеграцию с 1С, которая сейчас недоступна.',
      scope: 'documents',
      owner: 'Олег Петров',
      status: 'blocked',
      priority: 40,
      event: 'deal_stage_changed',
      condition: {
        stage: 'negotiation',
        minAmountRub: 100000,
        channel: 'any',
        requireContract: false,
      },
      action: {
        type: 'send_integration',
        targetValue: 'Создать черновик счёта',
        assignee: 'Олег Петров',
        integrationName: '1С:Бухгалтерия',
        integrationAvailable: false,
      },
    },
    {
      id: 'rule-telegram-alert',
      title: 'Уведомить в Telegram о просрочке этапа',
      description: 'Правило на паузе: коннектор Telegram Bot недоступен.',
      scope: 'processes',
      owner: 'Павел Морозов',
      status: 'paused',
      priority: 50,
      event: 'process_step_overdue',
      condition: {
        stage: 'any',
        minAmountRub: 0,
        channel: 'any',
        requireContract: false,
      },
      action: {
        type: 'send_integration',
        targetValue: 'Отправить алерт в чат отдела',
        assignee: 'Павел Морозов',
        integrationName: 'Telegram Bot',
        integrationAvailable: false,
      },
    },
  ]
}

export const DEMO_SAMPLES: readonly SampleEvent[] = [
  {
    id: 'sample-deal-conflict',
    title: 'Сделка #412 · Переговоры · 850 000 ₽ · договор',
    description: 'Показывает конфликт двух правил назначения отдела и недоступную интеграцию 1С.',
    event: 'deal_stage_changed',
    stage: 'negotiation',
    amountRub: 850000,
    channel: 'email',
    hasContract: true,
    documentRef: 'DEAL-412',
  },
  {
    id: 'sample-request-no-owner',
    title: 'Обращение #904 · Веб-форма · без исполнителя',
    description: 'Показывает блокировку правила из-за отсутствия назначенного исполнителя.',
    event: 'request_created',
    stage: 'proposal',
    amountRub: 0,
    channel: 'web_form',
    hasContract: false,
    documentRef: 'REQ-904',
  },
  {
    id: 'sample-process-overdue',
    title: 'Процесс #Д-412 · Просрочен этап 2',
    description: 'Показывает правило на паузе и недоступный канал уведомлений Telegram Bot.',
    event: 'process_step_overdue',
    stage: 'negotiation',
    amountRub: 850000,
    channel: 'email',
    hasContract: true,
    documentRef: 'DOC-412',
  },
]

export function cloneRule(rule: AutomationRule): AutomationRule {
  return {
    ...rule,
    condition: { ...rule.condition },
    action: { ...rule.action },
  }
}

export function formatRubAmount(amountRub: number): string {
  return `${amountRub.toLocaleString('ru-RU')} ₽`
}

export function describeRuleConditions(rule: AutomationRule): string[] {
  const parts: string[] = [`Событие: ${RULE_EVENT_LABELS[rule.event]}`]
  if (rule.condition.stage !== 'any') {
    parts.push(`Этап: ${DEAL_STAGE_LABELS[rule.condition.stage]}`)
  }
  if (rule.condition.minAmountRub > 0) {
    parts.push(`Сумма ≥ ${formatRubAmount(rule.condition.minAmountRub)}`)
  }
  if (rule.condition.channel !== 'any') {
    parts.push(`Канал: ${REQUEST_CHANNEL_LABELS[rule.condition.channel]}`)
  }
  if (rule.condition.requireContract) {
    parts.push('Приложен договор')
  }
  return parts
}

export function describeRuleEffect(rule: AutomationRule): string {
  const base = `${RULE_ACTION_LABELS[rule.action.type]}: «${rule.action.targetValue}»`
  if (rule.action.type === 'send_integration' && rule.action.integrationName) {
    const avail = rule.action.integrationAvailable === false ? 'недоступна' : 'доступна'
    return `${base} (${rule.action.integrationName} — ${avail})`
  }
  if (!rule.action.assignee || rule.action.assignee.trim() === '') {
    return `${base} (исполнитель не назначен)`
  }
  return `${base} → ${rule.action.assignee}`
}

export function getRuleCurrentStep(instance: ProcessInstance): ProcessInstanceStep | null {
  return (
    instance.steps.find((s) => s.status === 'current' || s.status === 'blocked_missing_assignee') ??
    null
  )
}

export function getRuleNextStep(instance: ProcessInstance): ProcessInstanceStep | null {
  const currentIdx = instance.steps.findIndex(
    (s) => s.status === 'current' || s.status === 'blocked_missing_assignee',
  )
  if (currentIdx === -1 || currentIdx >= instance.steps.length - 1) return null
  return instance.steps[currentIdx + 1] ?? null
}

export function evaluateRulesOnSample(
  rules: readonly AutomationRule[],
  sample: SampleEvent,
): DryRunResult {
  const evaluations: RuleEvaluationItem[] = rules.map((rule) => {
    const conditionSummary = describeRuleConditions(rule)
    const effectSummary = describeRuleEffect(rule)
    const missingAssignee =
      (rule.action.type === 'assign_role' ||
        rule.action.type === 'create_task' ||
        rule.action.type === 'set_owner') &&
      (!rule.action.assignee || rule.action.assignee.trim() === '')
    const unavailableIntegration =
      rule.action.type === 'send_integration' && rule.action.integrationAvailable === false

    if (rule.status === 'paused') {
      return {
        rule,
        matched: false,
        skipReason: 'Правило поставлено на паузу',
        conditionSummary,
        effectSummary,
        missingAssignee,
        unavailableIntegration,
      }
    }

    if (rule.event !== sample.event) {
      return {
        rule,
        matched: false,
        skipReason: `Другое событие (${RULE_EVENT_LABELS[rule.event]})`,
        conditionSummary,
        effectSummary,
        missingAssignee,
        unavailableIntegration,
      }
    }

    if (rule.condition.stage !== 'any' && rule.condition.stage !== sample.stage) {
      return {
        rule,
        matched: false,
        skipReason: `Этап не совпал (нужен «${DEAL_STAGE_LABELS[rule.condition.stage]}»)`,
        conditionSummary,
        effectSummary,
        missingAssignee,
        unavailableIntegration,
      }
    }

    if (sample.amountRub < rule.condition.minAmountRub) {
      return {
        rule,
        matched: false,
        skipReason: `Сумма меньше порога ${formatRubAmount(rule.condition.minAmountRub)}`,
        conditionSummary,
        effectSummary,
        missingAssignee,
        unavailableIntegration,
      }
    }

    if (rule.condition.channel !== 'any' && rule.condition.channel !== sample.channel) {
      return {
        rule,
        matched: false,
        skipReason: `Канал не совпал (нужен «${REQUEST_CHANNEL_LABELS[rule.condition.channel]}»)`,
        conditionSummary,
        effectSummary,
        missingAssignee,
        unavailableIntegration,
      }
    }

    if (rule.condition.requireContract && !sample.hasContract) {
      return {
        rule,
        matched: false,
        skipReason: 'Не приложен договор',
        conditionSummary,
        effectSummary,
        missingAssignee,
        unavailableIntegration,
      }
    }

    return {
      rule,
      matched: true,
      conditionSummary,
      effectSummary,
      missingAssignee,
      unavailableIntegration,
    }
  })

  const matchedRules = evaluations.filter((e) => e.matched)
  const skippedRules = evaluations.filter((e) => !e.matched)

  // Detect conflicts when >= 2 matched rules write different values to the same target field.
  const ownerRules = matchedRules.filter((e) => e.rule.action.type === 'set_owner')
  const conflicts: RuleConflict[] = []
  const distinctOwners = new Set(ownerRules.map((e) => e.rule.action.targetValue.trim()))
  if (ownerRules.length >= 2 && distinctOwners.size >= 2) {
    const ruleIds = ownerRules.map((e) => e.rule.id)
    const ruleTitles = ownerRules.map((e) => e.rule.title)
    const values = [...distinctOwners]
    conflicts.push({
      id: `conflict-assigned-team-${ruleIds.join('-')}`,
      targetField: 'assigned_team',
      targetLabel: 'Ответственный отдел',
      ruleIds,
      ruleTitles,
      values,
      message: `Конфликт двух правил: ${ruleTitles.join(' и ')} одновременно меняют поле «Ответственный отдел» на разные значения (${values.join(' / ')}).`,
    })
  }

  const missingAssigneeRules = matchedRules
    .filter((e) => e.missingAssignee)
    .map((e) => e.rule)
  const unavailableIntegrations = matchedRules
    .filter((e) => e.unavailableIntegration)
    .map((e) => e.rule)

  const blockerSummary: string[] = []
  for (const c of conflicts) blockerSummary.push(c.message)
  for (const r of missingAssigneeRules) {
    blockerSummary.push(`Отсутствует исполнитель в правиле «${r.title}».`)
  }
  for (const r of unavailableIntegrations) {
    blockerSummary.push(
      `Интеграция «${r.action.integrationName ?? 'внешний сервис'}» недоступна для правила «${r.title}».`,
    )
  }

  return {
    sampleId: sample.id,
    sampleTitle: sample.title,
    evaluations,
    matchedRules,
    skippedRules,
    conflicts,
    missingAssigneeRules,
    unavailableIntegrations,
    hasBlockers: blockerSummary.length > 0,
    blockerSummary,
  }
}
</script>

<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'

const props = withDefaults(
  defineProps<{
    initialTab?: AutomationTab
  }>(),
  {
    initialTab: 'processes',
  },
)

const activeTab = ref<AutomationTab>(props.initialTab)
watch(
  () => props.initialTab,
  (next) => {
    activeTab.value = next
  },
)

const processTemplates = ref<ProcessTemplate[]>(createInitialProcessTemplates())
const processInstances = ref<ProcessInstance[]>(createInitialProcessInstances())
const processStatusFilter = ref<'all' | ProcessInstanceStatus>('all')
const selectedInstanceId = ref<string>(processInstances.value[0]!.id)

const rules = ref<AutomationRule[]>(createInitialAutomationRules())
const selectedRuleId = ref<string>(rules.value[0]!.id)
const selectedSampleId = ref<string>(DEMO_SAMPLES[0]!.id)
const scopeFilter = ref<'all' | RuleScope>('all')

const simulationLog = ref<SimulationLogEntry[]>([])
const processProposal = ref<ProcessProposal | null>(null)
const lastProcessProposal = ref<ProcessProposal | null>(null)
const automationProposal = ref<AutomationProposal | null>(null)
const lastAutomationProposal = ref<AutomationProposal | null>(null)
const editorFeedback = ref<string | null>(null)
const logSeq = ref(1)

function nextLogTime(): string {
  const step = logSeq.value++
  const mm = String(step % 60).padStart(2, '0')
  return `12:${mm}`
}

function appendSimLog(entry: Omit<SimulationLogEntry, 'id' | 'timestamp'>): void {
  simulationLog.value.unshift({
    id: `sim-${logSeq.value}`,
    timestamp: nextLogTime(),
    ...entry,
  })
}

// ---------- Processes computed ----------
const filteredInstances = computed(() => {
  if (processStatusFilter.value === 'all') return processInstances.value
  return processInstances.value.filter((i) => i.status === processStatusFilter.value)
})

const selectedInstance = computed<ProcessInstance | null>(
  () =>
    processInstances.value.find((i) => i.id === selectedInstanceId.value) ??
    processInstances.value[0] ??
    null,
)

const selectedTemplate = computed<ProcessTemplate | null>(() => {
  const inst = selectedInstance.value
  if (!inst) return null
  return processTemplates.value.find((t) => t.id === inst.templateId) ?? null
})

const selectedCurrentStep = computed(() =>
  selectedInstance.value ? getRuleCurrentStep(selectedInstance.value) : null,
)

function selectProcessInstance(id: string): void {
  selectedInstanceId.value = id
  processProposal.value = null
}

function previewProcessAdvance(): void {
  const inst = selectedInstance.value
  const current = selectedCurrentStep.value
  if (!inst || !current) return

  const next = getRuleNextStep(inst)
  const blockedReason =
    current.status === 'blocked_missing_assignee' || !current.assignee
      ? `На этапе «${current.title}» не назначен исполнитель (${current.role}). Подтверждение заблокировано до назначения.`
      : current.integrationAvailable === false
        ? `Интеграция «${current.integrationName}» недоступна. Автоматический переход заблокирован.`
        : null

  const proposal: ProcessProposal = {
    id: `proc-prop-${Date.now()}-${logSeq.value}`,
    instanceId: inst.id,
    stepId: current.id,
    stepTitle: current.title,
    nextStepTitle: next ? next.title : null,
    status: 'pending',
    attempt: 1,
    blockedReason,
    summary: next
      ? `Локальный предпросмотр: завершить «${current.title}» и перейти к этапу «${next.title}» (${next.assignee ?? 'не назначен'}).`
      : `Локальный предпросмотр: завершить финальный этап «${current.title}» и закрыть маршрут.`,
  }
  processProposal.value = proposal
  lastProcessProposal.value = proposal
  appendSimLog({
    target: 'process',
    status: blockedReason ? 'blocked' : 'preview',
    title: `Предпросмотр шага «${current.title}»`,
    detail: blockedReason ?? `${proposal.summary} Без реальных эффектов.`,
    attempt: proposal.attempt,
  })
}

function confirmProcessProposal(): void {
  const proposal = processProposal.value
  const inst = selectedInstance.value
  if (!proposal || !inst || proposal.instanceId !== inst.id) return
  if (proposal.blockedReason) {
    appendSimLog({
      target: 'process',
      status: 'blocked',
      title: `Подтверждение заблокировано: «${proposal.stepTitle}»`,
      detail: proposal.blockedReason,
      attempt: proposal.attempt,
    })
    return
  }

  const idx = inst.steps.findIndex((s) => s.id === proposal.stepId)
  if (idx !== -1) {
    inst.steps[idx]!.status = 'done'
    const nextStep = inst.steps[idx + 1]
    if (nextStep) {
      if (nextStep.integrationAvailable === false) {
        nextStep.status = 'blocked_integration'
      } else if (!nextStep.assignee) {
        nextStep.status = 'blocked_missing_assignee'
        inst.status = 'missing_assignee'
      } else {
        nextStep.status = 'current'
        inst.status = 'in_progress'
      }
    } else {
      inst.status = 'completed'
    }
  }

  inst.log.unshift({
    id: `pl-${logSeq.value}`,
    timestamp: nextLogTime(),
    actor: 'Имитация (локально)',
    message: `Подтверждён шаг «${proposal.stepTitle}» (попытка #${proposal.attempt}) · без реальных эффектов`,
    kind: 'simulation',
  })
  const confirmed: ProcessProposal = { ...proposal, status: 'confirmed' }
  processProposal.value = null
  lastProcessProposal.value = confirmed
  appendSimLog({
    target: 'process',
    status: 'confirmed',
    title: `Подтверждён переход: «${proposal.stepTitle}»`,
    detail: 'Изменения применены только в локальном макете, документ не затронут.',
    attempt: proposal.attempt,
  })
}

function cancelProcessProposal(): void {
  const proposal = processProposal.value
  if (!proposal) return
  const cancelled: ProcessProposal = { ...proposal, status: 'cancelled' }
  processProposal.value = null
  lastProcessProposal.value = cancelled
  appendSimLog({
    target: 'process',
    status: 'cancelled',
    title: `Отменено предложение: «${proposal.stepTitle}»`,
    detail: 'Локальная отмена, маршрут и документы не изменены.',
    attempt: proposal.attempt,
  })
}

function retryLastProcessProposal(): void {
  const last = lastProcessProposal.value
  if (!last) return
  const inst = processInstances.value.find((i) => i.id === last.instanceId)
  if (!inst) return
  selectedInstanceId.value = inst.id
  const nextAttempt = last.attempt + 1
  const retried: ProcessProposal = {
    ...last,
    id: `proc-prop-${Date.now()}-${logSeq.value}`,
    status: 'pending',
    attempt: nextAttempt,
  }
  processProposal.value = retried
  lastProcessProposal.value = retried
  appendSimLog({
    target: 'process',
    status: 'retried',
    title: `Повтор предложения: «${retried.stepTitle}»`,
    detail: `Попытка #${nextAttempt}. Только локальная имитация.`,
    attempt: nextAttempt,
  })
}

function assignDemoExecutor(stepId: string): void {
  const inst = selectedInstance.value
  if (!inst) return
  const step = inst.steps.find((s) => s.id === stepId)
  if (!step) return
  step.assignee = 'Елена Кузнецова (демо)'
  step.status = 'current'
  step.note = 'Демо-исполнитель назначен локально'
  inst.status = 'in_progress'
  inst.log.unshift({
    id: `pl-${logSeq.value}`,
    timestamp: nextLogTime(),
    actor: 'Имитация (локально)',
    message: `Назначен демо-исполнитель для этапа «${step.title}»`,
    kind: 'simulation',
  })
  if (processProposal.value?.stepId === stepId) {
    processProposal.value = {
      ...processProposal.value,
      blockedReason: null,
    }
  }
  appendSimLog({
    target: 'process',
    status: 'edited',
    title: `Назначен демо-исполнитель: «${step.title}»`,
    detail: 'Локальная правка состояния макета.',
    attempt: 1,
  })
}

// ---------- Automation computed & editor ----------
const filteredRules = computed(() => {
  if (scopeFilter.value === 'all') return rules.value
  return rules.value.filter((r) => r.scope === scopeFilter.value)
})

const selectedSample = computed<SampleEvent>(
  () => DEMO_SAMPLES.find((s) => s.id === selectedSampleId.value) ?? DEMO_SAMPLES[0]!,
)

const dryRun = computed<DryRunResult>(() =>
  evaluateRulesOnSample(rules.value, selectedSample.value),
)

const draft = reactive({
  id: '',
  title: '',
  description: '',
  scope: 'deals' as RuleScope,
  owner: '',
  status: 'active' as RuleStatus,
  priority: 10,
  event: 'deal_stage_changed' as RuleTriggerEvent,
  stage: 'negotiation' as DealStageFilter,
  minAmountRub: 0,
  channel: 'any' as RequestChannelFilter,
  requireContract: false,
  actionType: 'set_owner' as RuleActionType,
  targetValue: '',
  assignee: '',
  integrationName: '',
  integrationAvailable: false,
})

function loadRuleIntoEditor(rule: AutomationRule): void {
  selectedRuleId.value = rule.id
  draft.id = rule.id
  draft.title = rule.title
  draft.description = rule.description
  draft.scope = rule.scope
  draft.owner = rule.owner
  draft.status = rule.status
  draft.priority = rule.priority
  draft.event = rule.event
  draft.stage = rule.condition.stage
  draft.minAmountRub = rule.condition.minAmountRub
  draft.channel = rule.condition.channel
  draft.requireContract = rule.condition.requireContract
  draft.actionType = rule.action.type
  draft.targetValue = rule.action.targetValue
  draft.assignee = rule.action.assignee ?? ''
  draft.integrationName = rule.action.integrationName ?? ''
  draft.integrationAvailable = rule.action.integrationAvailable ?? false
  editorFeedback.value = null
}

loadRuleIntoEditor(rules.value[0]!)

function saveRuleLocally(): void {
  const target = rules.value.find((r) => r.id === draft.id)
  if (!target) return
  target.title = draft.title.trim() || target.title
  target.description = draft.description.trim()
  target.scope = draft.scope
  target.owner = draft.owner.trim() || target.owner
  target.status = draft.status
  target.priority = Number.isFinite(draft.priority) ? draft.priority : target.priority
  target.event = draft.event
  target.condition = {
    stage: draft.stage,
    minAmountRub: Math.max(0, Number(draft.minAmountRub) || 0),
    channel: draft.channel,
    requireContract: draft.requireContract,
  }
  target.action = {
    type: draft.actionType,
    targetValue: draft.targetValue.trim() || 'Действие (демо)',
    assignee: draft.assignee.trim() ? draft.assignee.trim() : null,
    integrationName:
      draft.actionType === 'send_integration'
        ? draft.integrationName.trim() || 'Внешний сервис'
        : undefined,
    integrationAvailable:
      draft.actionType === 'send_integration' ? draft.integrationAvailable : undefined,
  }
  editorFeedback.value = 'Изменения сохранены локально в макете (0 API-запросов).'
  appendSimLog({
    target: 'automation',
    status: 'edited',
    title: `Обновлено правило «${target.title}»`,
    detail: 'Триггер, условие и действие обновлены только в памяти браузера.',
    attempt: 1,
  })
}

function addLocalRule(): void {
  const idx = rules.value.length + 1
  const created: AutomationRule = {
    id: `rule-local-${idx}`,
    title: `Новое демо-правило #${idx}`,
    description: 'Черновик правила в локальном макете.',
    scope: 'deals',
    owner: 'Демо-владелец',
    status: 'paused',
    priority: 100 + idx,
    event: 'deal_stage_changed',
    condition: {
      stage: 'negotiation',
      minAmountRub: 0,
      channel: 'any',
      requireContract: false,
    },
    action: {
      type: 'create_task',
      targetValue: 'Проверить сделку вручную',
      assignee: 'Анна Смирнова',
    },
  }
  rules.value.push(created)
  loadRuleIntoEditor(created)
  editorFeedback.value = 'Создан локальный черновик правила (не отправлен на сервер).'
}

function runAutomationPreview(): void {
  const result = evaluateRulesOnSample(rules.value, selectedSample.value)
  const proposal: AutomationProposal = {
    id: `auto-prop-${Date.now()}-${logSeq.value}`,
    sampleId: result.sampleId,
    sampleTitle: result.sampleTitle,
    status: 'pending',
    attempt: 1,
    dryRun: result,
    canConfirm: result.matchedRules.length > 0 && !result.hasBlockers,
    blockedReasons: result.blockerSummary,
  }
  automationProposal.value = proposal
  lastAutomationProposal.value = proposal
  appendSimLog({
    target: 'automation',
    status: result.hasBlockers ? 'blocked' : 'preview',
    title: `Предпросмотр запуска: ${result.sampleTitle}`,
    detail: result.hasBlockers
      ? `Обнаружено блокировок: ${result.blockerSummary.length}. Робот не запущен.`
      : `Совпало правил: ${result.matchedRules.length}. Конфликтов нет. Без реальных эффектов.`,
    attempt: proposal.attempt,
  })
}

function confirmAutomationProposal(): void {
  const proposal = automationProposal.value
  if (!proposal) return
  if (!proposal.canConfirm) {
    appendSimLog({
      target: 'automation',
      status: 'blocked',
      title: `Подтверждение заблокировано: ${proposal.sampleTitle}`,
      detail: proposal.blockedReasons.join(' '),
      attempt: proposal.attempt,
    })
    return
  }

  const confirmed: AutomationProposal = { ...proposal, status: 'confirmed' }
  automationProposal.value = null
  lastAutomationProposal.value = confirmed
  appendSimLog({
    target: 'automation',
    status: 'confirmed',
    title: `Подтверждено (локально): ${proposal.sampleTitle}`,
    detail: `Применено к предпросмотру ${proposal.dryRun.matchedRules.length} правил(а) без запуска робота и без изменения документов.`,
    attempt: proposal.attempt,
  })
}

function cancelAutomationProposal(): void {
  const proposal = automationProposal.value
  if (!proposal) return
  const cancelled: AutomationProposal = { ...proposal, status: 'cancelled' }
  automationProposal.value = null
  lastAutomationProposal.value = cancelled
  appendSimLog({
    target: 'automation',
    status: 'cancelled',
    title: `Отменено предложение: ${proposal.sampleTitle}`,
    detail: 'Действия не выполнялись, состояние документов не изменилось.',
    attempt: proposal.attempt,
  })
}

function retryLastAutomationProposal(): void {
  const last = lastAutomationProposal.value
  if (!last) return
  const sample = DEMO_SAMPLES.find((s) => s.id === last.sampleId) ?? selectedSample.value
  selectedSampleId.value = sample.id
  const result = evaluateRulesOnSample(rules.value, sample)
  const nextAttempt = last.attempt + 1
  const retried: AutomationProposal = {
    id: `auto-prop-${Date.now()}-${logSeq.value}`,
    sampleId: sample.id,
    sampleTitle: sample.title,
    status: 'pending',
    attempt: nextAttempt,
    dryRun: result,
    canConfirm: result.matchedRules.length > 0 && !result.hasBlockers,
    blockedReasons: result.blockerSummary,
  }
  automationProposal.value = retried
  lastAutomationProposal.value = retried
  appendSimLog({
    target: 'automation',
    status: 'retried',
    title: `Повтор предпросмотра: ${sample.title}`,
    detail: `Попытка #${nextAttempt}. Проверка выполнена заново по текущим локальным правилам.`,
    attempt: nextAttempt,
  })
}

function resetDemoState(): void {
  processTemplates.value = createInitialProcessTemplates()
  processInstances.value = createInitialProcessInstances()
  selectedInstanceId.value = processInstances.value[0]!.id
  rules.value = createInitialAutomationRules()
  loadRuleIntoEditor(rules.value[0]!)
  selectedSampleId.value = DEMO_SAMPLES[0]!.id
  processProposal.value = null
  lastProcessProposal.value = null
  automationProposal.value = null
  lastAutomationProposal.value = null
  simulationLog.value = []
  editorFeedback.value = 'Демо-данные сброшены к исходному состоянию.'
}
</script>

<template>
  <section class="ap-root" data-testid="automation-prototype">
    <!-- Explicit Prototype Honesty Banner -->
    <div class="ap-banner" role="status" data-testid="automation-prototype-banner">
      <div class="ap-banner-main">
        <span class="ap-badge ap-badge-warn" data-testid="automation-banner-label">
          {{ AUTOMATION_PROTOTYPE_BANNER }}
        </span>
        <span class="ap-badge ap-badge-neutral" data-testid="automation-network-badge">
          0 API-запросов · локальная имитация
        </span>
      </div>
      <p class="ap-banner-note">
        Имитация не запускает робота, не отправляет сообщения во внешние сервисы и не меняет документы.
      </p>
    </div>

    <!-- Header & Tabs -->
    <header class="ap-header">
      <div>
        <h1 class="ap-title">Процессы и автоматизация</h1>
        <p class="ap-subtitle">
          Локальный макет: маршруты согласования, проверка конфликтов и предпросмотр правил.
        </p>
      </div>
      <div class="ap-header-actions">
        <button
          type="button"
          class="ap-btn ap-btn-secondary"
          data-testid="automation-reset-btn"
          @click="resetDemoState"
        >
          Сбросить демо
        </button>
      </div>
    </header>

    <!-- Concept Distinction Strip -->
    <div class="ap-concepts" data-testid="concept-legend" aria-label="Различие сущностей">
      <div class="ap-concept-card">
        <strong>Описание последовательности</strong>
        <span>Шаблон шагов, ролей и SLA без конкретного документа.</span>
      </div>
      <div class="ap-concept-card">
        <strong>Экземпляр процесса</strong>
        <span>Конкретный запуск с владельцем, этапом, исполнителем и журналом.</span>
      </div>
      <div class="ap-concept-card">
        <strong>Правило автоматизации</strong>
        <span>Цепочка «Событие → Условие → Действие» и проверка конфликтов.</span>
      </div>
    </div>

    <nav class="ap-tabs" role="tablist" aria-label="Разделы процессов и автоматизации">
      <button
        type="button"
        role="tab"
        :aria-selected="activeTab === 'processes'"
        class="ap-tab"
        :class="{ 'is-active': activeTab === 'processes' }"
        data-testid="tab-processes"
        @click="activeTab = 'processes'"
      >
        Процессы (/work/processes)
      </button>
      <button
        type="button"
        role="tab"
        :aria-selected="activeTab === 'automation'"
        class="ap-tab"
        :class="{ 'is-active': activeTab === 'automation' }"
        data-testid="tab-automation"
        @click="activeTab = 'automation'"
      >
        Автоматизация (/work/automation)
      </button>
    </nav>

    <!-- ==================== TAB 1: PROCESSES ==================== -->
    <div v-if="activeTab === 'processes'" class="ap-panel" data-testid="panel-processes">
      <!-- Catalog of Process Templates -->
      <section class="ap-card">
        <h2 class="ap-section-title">Описания последовательностей (шаблоны)</h2>
        <div class="ap-template-grid">
          <article
            v-for="tpl in processTemplates"
            :key="tpl.id"
            class="ap-template-item"
            :data-testid="`process-template-${tpl.id}`"
          >
            <div class="ap-row-between">
              <strong>{{ tpl.title }}</strong>
              <span class="ap-pill ap-pill-neutral">{{ AUTOMATION_SCOPE_LABELS[tpl.scope] }}</span>
            </div>
            <p class="ap-muted ap-small">{{ tpl.description }}</p>
            <div class="ap-meta-row ap-small">
              <span>Владелец: <strong>{{ tpl.owner }}</strong></span>
              <span>Шагов: {{ tpl.steps.length }}</span>
            </div>
          </article>
        </div>
      </section>

      <!-- Instances List + Detail -->
      <div class="ap-split">
        <section class="ap-card">
          <div class="ap-row-between ap-wrap">
            <h2 class="ap-section-title">Экземпляры процессов</h2>
            <select
              v-model="processStatusFilter"
              class="ap-input ap-select-compact"
              aria-label="Фильтр по статусу процесса"
              data-testid="process-status-filter"
            >
              <option value="all">Все статусы</option>
              <option value="in_progress">В работе</option>
              <option value="missing_assignee">Нет исполнителя</option>
              <option value="completed">Завершён</option>
            </select>
          </div>

          <ul class="ap-instance-list">
            <li v-for="inst in filteredInstances" :key="inst.id">
              <button
                type="button"
                class="ap-instance-btn"
                :class="{ 'is-selected': selectedInstance?.id === inst.id }"
                :data-testid="`process-instance-${inst.id}`"
                @click="selectProcessInstance(inst.id)"
              >
                <div class="ap-row-between">
                  <strong class="ap-text-left">{{ inst.title }}</strong>
                  <span
                    class="ap-pill"
                    :class="
                      inst.status === 'missing_assignee'
                        ? 'ap-pill-danger'
                        : inst.status === 'completed'
                          ? 'ap-pill-ok'
                          : 'ap-pill-info'
                    "
                  >
                    {{ PROCESS_STATUS_LABELS[inst.status] }}
                  </span>
                </div>
                <div class="ap-meta-row ap-small ap-muted">
                  <span>Владелец: {{ inst.owner }}</span>
                  <span>Документ: {{ inst.documentRef }}</span>
                </div>
                <div class="ap-small ap-muted">
                  Текущий этап:
                  <strong>{{ getRuleCurrentStep(inst)?.title ?? 'Завершён' }}</strong>
                  · Исполнитель:
                  <strong>{{ getRuleCurrentStep(inst)?.assignee ?? 'не назначен' }}</strong>
                </div>
              </button>
            </li>
          </ul>
        </section>

        <section v-if="selectedInstance" class="ap-card" data-testid="process-detail">
          <div class="ap-row-between ap-wrap">
            <div>
              <h2 class="ap-section-title">{{ selectedInstance.title }}</h2>
              <p class="ap-small ap-muted">
                Шаблон: <strong>{{ selectedTemplate?.title ?? '—' }}</strong>
                · Владелец: <strong>{{ selectedInstance.owner }}</strong>
                · Документ: <strong>{{ selectedInstance.documentRef }}</strong>
              </p>
            </div>
            <span
              class="ap-pill"
              :class="
                selectedInstance.status === 'missing_assignee'
                  ? 'ap-pill-danger'
                  : selectedInstance.status === 'completed'
                    ? 'ap-pill-ok'
                    : 'ap-pill-info'
              "
            >
              {{ PROCESS_STATUS_LABELS[selectedInstance.status] }}
            </span>
          </div>

          <div
            v-if="selectedInstance.status === 'missing_assignee'"
            class="ap-alert ap-alert-danger"
            role="alert"
            data-testid="process-missing-assignee-alert"
          >
            <strong>Отсутствует исполнитель.</strong>
            Маршрут приостановлен на этапе «{{ selectedCurrentStep?.title }}». Подтверждение перехода заблокировано.
          </div>

          <!-- Vertical steps timeline (desktop & mobile) -->
          <h3 class="ap-subsection-title">Шаги маршрута</h3>
          <ol class="ap-steps-vertical" data-testid="process-steps-list">
            <li
              v-for="(step, idx) in selectedInstance.steps"
              :key="step.id"
              class="ap-step-item"
              :class="`is-${step.status}`"
              :data-testid="`process-step-${step.id}`"
            >
              <div class="ap-row-between ap-wrap">
                <strong>{{ idx + 1 }}. {{ step.title }}</strong>
                <span
                  class="ap-pill"
                  :class="
                    step.status === 'done'
                      ? 'ap-pill-ok'
                      : step.status === 'current'
                        ? 'ap-pill-info'
                        : step.status === 'blocked_missing_assignee' ||
                            step.status === 'blocked_integration'
                          ? 'ap-pill-danger'
                          : 'ap-pill-neutral'
                  "
                >
                  {{ PROCESS_STEP_STATUS_LABELS[step.status] }}
                </span>
              </div>
              <div class="ap-meta-row ap-small">
                <span>Роль: {{ step.role }}</span>
                <span>
                  Ожидаемый исполнитель:
                  <strong :class="{ 'ap-danger-text': !step.assignee }">
                    {{ step.assignee ?? 'не назначен' }}
                  </strong>
                </span>
                <span class="ap-muted">SLA: {{ step.slaLabel }}</span>
              </div>
              <div v-if="step.integrationAvailable === false" class="ap-small ap-danger-text">
                Недоступная интеграция: {{ step.integrationName }}
              </div>
              <p v-if="step.note" class="ap-small ap-muted">{{ step.note }}</p>
              <div v-if="step.status === 'blocked_missing_assignee'" class="ap-inline-actions">
                <button
                  type="button"
                  class="ap-btn ap-btn-secondary"
                  :data-testid="`assign-demo-executor-${step.id}`"
                  @click="assignDemoExecutor(step.id)"
                >
                  Назначить демо-исполнителя
                </button>
              </div>
            </li>
          </ol>

          <!-- Action Proposal Controls -->
          <div class="ap-action-bar">
            <button
              type="button"
              class="ap-btn ap-btn-primary"
              :disabled="!selectedCurrentStep"
              data-testid="process-preview-btn"
              @click="previewProcessAdvance"
            >
              Предпросмотр следующего шага
            </button>
            <button
              type="button"
              class="ap-btn ap-btn-secondary"
              :disabled="!lastProcessProposal"
              data-testid="process-retry-btn"
              @click="retryLastProcessProposal"
            >
              Повторить предложенное действие
            </button>
          </div>

          <div
            v-if="processProposal"
            class="ap-proposal"
            data-testid="process-proposal-card"
          >
            <div class="ap-row-between ap-wrap">
              <strong>Предложенное действие (попытка #{{ processProposal.attempt }})</strong>
              <span class="ap-pill ap-pill-warn">без реальных эффектов</span>
            </div>
            <p class="ap-small">{{ processProposal.summary }}</p>
            <p
              v-if="processProposal.blockedReason"
              class="ap-small ap-danger-text"
              data-testid="process-proposal-blocked-reason"
            >
              {{ processProposal.blockedReason }}
            </p>
            <div class="ap-inline-actions">
              <button
                type="button"
                class="ap-btn ap-btn-primary"
                :disabled="Boolean(processProposal.blockedReason)"
                data-testid="process-confirm-btn"
                @click="confirmProcessProposal"
              >
                Подтвердить (локально)
              </button>
              <button
                type="button"
                class="ap-btn ap-btn-secondary"
                data-testid="process-cancel-btn"
                @click="cancelProcessProposal"
              >
                Отменить
              </button>
            </div>
          </div>

          <!-- Process Log -->
          <h3 class="ap-subsection-title">Журнал процесса</h3>
          <ul class="ap-log-list" data-testid="process-log-list">
            <li
              v-for="entry in selectedInstance.log"
              :key="entry.id"
              class="ap-log-item"
              :class="`kind-${entry.kind}`"
            >
              <span class="ap-log-time">{{ entry.timestamp }}</span>
              <div>
                <strong>{{ entry.actor }}</strong>
                <span class="ap-muted"> — {{ entry.message }}</span>
              </div>
            </li>
          </ul>
        </section>
      </div>
    </div>

    <!-- ==================== TAB 2: AUTOMATION ==================== -->
    <div v-else class="ap-panel" data-testid="panel-automation">
      <!-- Rules Catalog (Table on desktop, cards preserving status + owner on mobile) -->
      <section class="ap-card">
        <div class="ap-row-between ap-wrap">
          <div>
            <h2 class="ap-section-title">Правила автоматизации (Событие → Условие → Действие)</h2>
            <p class="ap-small ap-muted">
              Выберите правило для локального редактирования и проверки на примере.
            </p>
          </div>
          <div class="ap-inline-actions">
            <select
              v-model="scopeFilter"
              class="ap-input ap-select-compact"
              aria-label="Фильтр по области"
              data-testid="rule-scope-filter"
            >
              <option value="all">Все области</option>
              <option value="deals">Сделки</option>
              <option value="processes">Процессы</option>
              <option value="requests">Обращения</option>
              <option value="documents">Документы</option>
            </select>
            <button
              type="button"
              class="ap-btn ap-btn-secondary"
              data-testid="add-local-rule-btn"
              @click="addLocalRule"
            >
              + Новое правило (локально)
            </button>
          </div>
        </div>

        <div class="ap-table-wrap">
          <table class="ap-table" data-testid="rules-table">
            <thead>
              <tr>
                <th>Правило</th>
                <th>Область</th>
                <th>Событие → Условие → Действие</th>
                <th>Владелец</th>
                <th>Статус</th>
              </tr>
            </thead>
            <tbody>
              <tr
                v-for="rule in filteredRules"
                :key="rule.id"
                :class="{ 'is-selected': selectedRuleId === rule.id }"
                :data-testid="`rule-row-${rule.id}`"
                @click="loadRuleIntoEditor(rule)"
              >
                <td data-label="Правило">
                  <button
                    type="button"
                    class="ap-link-btn"
                    :data-testid="`select-rule-${rule.id}`"
                    @click.stop="loadRuleIntoEditor(rule)"
                  >
                    {{ rule.title }}
                  </button>
                </td>
                <td data-label="Область">{{ AUTOMATION_SCOPE_LABELS[rule.scope] }}</td>
                <td data-label="Схема" class="ap-small">
                  <div><strong>{{ RULE_EVENT_LABELS[rule.event] }}</strong></div>
                  <ul class="ap-compact-list">
                    <li v-for="(cond, i) in describeRuleConditions(rule).slice(1)" :key="i">
                      {{ cond }}
                    </li>
                    <li v-if="describeRuleConditions(rule).length === 1">Без доп. условий</li>
                  </ul>
                  <div class="ap-effect-line">→ {{ describeRuleEffect(rule) }}</div>
                  <div
                    v-if="rule.action.type === 'send_integration' && rule.action.integrationAvailable === false"
                    class="ap-danger-text"
                    :data-testid="`unavailable-badge-${rule.id}`"
                  >
                    Интеграция недоступна: {{ rule.action.integrationName }}
                  </div>
                </td>
                <td data-label="Владелец" class="ap-owner-cell">{{ rule.owner }}</td>
                <td data-label="Статус" class="ap-status-cell">
                  <span
                    class="ap-pill"
                    :class="
                      rule.status === 'active'
                        ? 'ap-pill-ok'
                        : rule.status === 'paused'
                          ? 'ap-pill-neutral'
                          : 'ap-pill-danger'
                    "
                  >
                    {{ RULE_STATUS_LABELS[rule.status] }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <div class="ap-split">
        <!-- Local Rule Editor -->
        <section class="ap-card" data-testid="rule-editor">
          <h2 class="ap-section-title">Редактор правила (локально)</h2>
          <p class="ap-small ap-muted">
            Изменения триггера, условия и действия сохраняются только в этом макете.
          </p>

          <form class="ap-form" @submit.prevent="saveRuleLocally">
            <label class="ap-field">
              <span>Название правила</span>
              <input v-model="draft.title" type="text" class="ap-input" data-testid="editor-title" />
            </label>

            <div class="ap-form-row">
              <label class="ap-field">
                <span>Область</span>
                <select v-model="draft.scope" class="ap-input" data-testid="editor-scope">
                  <option value="deals">Сделки</option>
                  <option value="processes">Процессы</option>
                  <option value="requests">Обращения</option>
                  <option value="documents">Документы</option>
                </select>
              </label>

              <label class="ap-field">
                <span>Статус</span>
                <select v-model="draft.status" class="ap-input" data-testid="editor-status">
                  <option value="active">Активно</option>
                  <option value="paused">На паузе</option>
                  <option value="warning">Нужна настройка</option>
                  <option value="blocked">Интеграция недоступна</option>
                </select>
              </label>
            </div>

            <label class="ap-field">
              <span>Владелец</span>
              <input v-model="draft.owner" type="text" class="ap-input" data-testid="editor-owner" />
            </label>

            <fieldset class="ap-fieldset">
              <legend>1. Событие (триггер)</legend>
              <label class="ap-field">
                <span>Событие запуска</span>
                <select v-model="draft.event" class="ap-input" data-testid="editor-event">
                  <option value="deal_stage_changed">Сменился этап сделки</option>
                  <option value="request_created">Создано обращение</option>
                  <option value="process_step_overdue">Просрочен этап процесса</option>
                </select>
              </label>
            </fieldset>

            <fieldset class="ap-fieldset">
              <legend>2. Условие</legend>
              <div class="ap-form-row">
                <label class="ap-field">
                  <span>Этап сделки</span>
                  <select v-model="draft.stage" class="ap-input" data-testid="editor-stage">
                    <option value="any">Любой этап</option>
                    <option value="negotiation">Переговоры</option>
                    <option value="proposal">Коммерческое предложение</option>
                    <option value="closed_won">Успешно закрыта</option>
                  </select>
                </label>
                <label class="ap-field">
                  <span>Мин. сумма (₽)</span>
                  <input
                    v-model.number="draft.minAmountRub"
                    type="number"
                    min="0"
                    step="10000"
                    class="ap-input"
                    data-testid="editor-min-amount"
                  />
                </label>
              </div>
              <div class="ap-form-row">
                <label class="ap-field">
                  <span>Канал обращения</span>
                  <select v-model="draft.channel" class="ap-input" data-testid="editor-channel">
                    <option value="any">Любой канал</option>
                    <option value="web_form">Веб-форма</option>
                    <option value="email">Электронная почта</option>
                  </select>
                </label>
                <label class="ap-checkbox">
                  <input
                    v-model="draft.requireContract"
                    type="checkbox"
                    data-testid="editor-require-contract"
                  />
                  <span>Приложен договор</span>
                </label>
              </div>
            </fieldset>

            <fieldset class="ap-fieldset">
              <legend>3. Действие</legend>
              <label class="ap-field">
                <span>Тип действия</span>
                <select v-model="draft.actionType" class="ap-input" data-testid="editor-action-type">
                  <option value="set_owner">Назначить ответственный отдел</option>
                  <option value="create_task">Создать задачу</option>
                  <option value="assign_role">Назначить по роли</option>
                  <option value="send_integration">Отправить во внешнюю систему</option>
                </select>
              </label>

              <label class="ap-field">
                <span>Значение / цель действия</span>
                <input
                  v-model="draft.targetValue"
                  type="text"
                  class="ap-input"
                  data-testid="editor-target-value"
                />
              </label>

              <label class="ap-field">
                <span>Исполнитель (оставьте пустым для проверки ошибки)</span>
                <input
                  v-model="draft.assignee"
                  type="text"
                  class="ap-input"
                  placeholder="Не назначен"
                  data-testid="editor-assignee"
                />
              </label>

              <div v-if="draft.actionType === 'send_integration'" class="ap-form-row">
                <label class="ap-field">
                  <span>Интеграция</span>
                  <input
                    v-model="draft.integrationName"
                    type="text"
                    class="ap-input"
                    data-testid="editor-integration-name"
                  />
                </label>
                <label class="ap-checkbox">
                  <input
                    v-model="draft.integrationAvailable"
                    type="checkbox"
                    data-testid="editor-integration-available"
                  />
                  <span>Интеграция доступна</span>
                </label>
              </div>
            </fieldset>

            <div class="ap-inline-actions">
              <button
                type="submit"
                class="ap-btn ap-btn-primary"
                data-testid="editor-save-btn"
              >
                Сохранить в макете
              </button>
            </div>
            <p v-if="editorFeedback" class="ap-small ap-ok-text" data-testid="editor-feedback">
              {{ editorFeedback }}
            </p>
          </form>
        </section>

        <!-- Dry-Run Preview & Action Confirmation -->
        <section class="ap-card" data-testid="dry-run-panel">
          <h2 class="ap-section-title">Предварительный разбор на примере</h2>
          <label class="ap-field">
            <span>Пример события</span>
            <select
              v-model="selectedSampleId"
              class="ap-input"
              data-testid="sample-event-select"
            >
              <option v-for="sample in DEMO_SAMPLES" :key="sample.id" :value="sample.id">
                {{ sample.title }}
              </option>
            </select>
          </label>
          <p class="ap-small ap-muted">{{ selectedSample.description }}</p>

          <!-- Conflicts & Blockers -->
          <div
            v-if="dryRun.conflicts.length"
            class="ap-alert ap-alert-danger"
            role="alert"
            data-testid="dry-run-conflict-alert"
          >
            <strong>Обнаружен конфликт правил ({{ dryRun.conflicts.length }}):</strong>
            <ul class="ap-compact-list">
              <li v-for="conflict in dryRun.conflicts" :key="conflict.id">
                {{ conflict.message }}
              </li>
            </ul>
          </div>

          <div
            v-if="dryRun.missingAssigneeRules.length"
            class="ap-alert ap-alert-danger"
            role="alert"
            data-testid="dry-run-missing-assignee-alert"
          >
            <strong>Отсутствует исполнитель:</strong>
            <ul class="ap-compact-list">
              <li v-for="rule in dryRun.missingAssigneeRules" :key="rule.id">
                «{{ rule.title }}» — заполните поле «Исполнитель».
              </li>
            </ul>
          </div>

          <div
            v-if="dryRun.unavailableIntegrations.length"
            class="ap-alert ap-alert-warn"
            role="status"
            data-testid="dry-run-unavailable-alert"
          >
            <strong>Недоступные интеграции:</strong>
            <ul class="ap-compact-list">
              <li v-for="rule in dryRun.unavailableIntegrations" :key="rule.id">
                «{{ rule.title }}» — {{ rule.action.integrationName }} не подключена.
              </li>
            </ul>
          </div>

          <!-- Matched rules & consequences as vertical list (mobile-friendly) -->
          <h3 class="ap-subsection-title">
            Сработавшие правила ({{ dryRun.matchedRules.length }})
          </h3>
          <ul v-if="dryRun.matchedRules.length" class="ap-eval-list" data-testid="matched-rules-list">
            <li
              v-for="item in dryRun.matchedRules"
              :key="item.rule.id"
              class="ap-eval-item"
              :class="{ 'has-warning': item.missingAssignee || item.unavailableIntegration }"
            >
              <div class="ap-row-between ap-wrap">
                <strong>{{ item.rule.title }}</strong>
                <span class="ap-pill ap-pill-neutral">{{ item.rule.owner }}</span>
              </div>
              <div class="ap-small ap-muted">Условия:</div>
              <ul class="ap-compact-list ap-small">
                <li v-for="(c, i) in item.conditionSummary" :key="i">{{ c }}</li>
              </ul>
              <div class="ap-small">
                <strong>Последствие (имитация):</strong> {{ item.effectSummary }}
              </div>
            </li>
          </ul>
          <p v-else class="ap-small ap-muted">Ни одно активное правило не совпало с примером.</p>

          <!-- Preview / Confirm / Cancel / Retry -->
          <div class="ap-action-bar">
            <button
              type="button"
              class="ap-btn ap-btn-primary"
              data-testid="automation-preview-btn"
              @click="runAutomationPreview"
            >
              Запустить предпросмотр (имитация)
            </button>
            <button
              type="button"
              class="ap-btn ap-btn-secondary"
              :disabled="!lastAutomationProposal"
              data-testid="automation-retry-btn"
              @click="retryLastAutomationProposal"
            >
              Повторить предложенное действие
            </button>
          </div>

          <div
            v-if="automationProposal"
            class="ap-proposal"
            data-testid="automation-proposal-card"
          >
            <div class="ap-row-between ap-wrap">
              <strong>
                Предпросмотр запуска (попытка #{{ automationProposal.attempt }})
              </strong>
              <span class="ap-pill ap-pill-warn">без реальных эффектов</span>
            </div>
            <p class="ap-small">
              Пример: <strong>{{ automationProposal.sampleTitle }}</strong> ·
              Совпало правил: {{ automationProposal.dryRun.matchedRules.length }}
            </p>
            <ul
              v-if="automationProposal.blockedReasons.length"
              class="ap-compact-list ap-small ap-danger-text"
              data-testid="automation-proposal-blockers"
            >
              <li v-for="(reason, idx) in automationProposal.blockedReasons" :key="idx">
                {{ reason }}
              </li>
            </ul>
            <div class="ap-inline-actions">
              <button
                type="button"
                class="ap-btn ap-btn-primary"
                :disabled="!automationProposal.canConfirm"
                data-testid="automation-confirm-btn"
                @click="confirmAutomationProposal"
              >
                Подтвердить (без реальных эффектов)
              </button>
              <button
                type="button"
                class="ap-btn ap-btn-secondary"
                data-testid="automation-cancel-btn"
                @click="cancelAutomationProposal"
              >
                Отменить
              </button>
            </div>
          </div>

          <!-- Skipped rules -->
          <details class="ap-details">
            <summary class="ap-small">
              Пропущенные правила ({{ dryRun.skippedRules.length }})
            </summary>
            <ul class="ap-compact-list ap-small ap-muted">
              <li v-for="item in dryRun.skippedRules" :key="item.rule.id">
                <strong>{{ item.rule.title }}</strong> — {{ item.skipReason }}
              </li>
            </ul>
          </details>
        </section>
      </div>
    </div>

    <!-- Local Simulation Journal -->
    <section class="ap-card" data-testid="simulation-log-panel">
      <h2 class="ap-section-title">Локальный журнал имитаций ({{ simulationLog.length }})</h2>
      <p v-if="!simulationLog.length" class="ap-small ap-muted">
        Запустите предпросмотр шага или правила, чтобы увидеть историю подтверждений, отмен и повторов.
      </p>
      <ul v-else class="ap-log-list" data-testid="simulation-log-list">
        <li
          v-for="entry in simulationLog"
          :key="entry.id"
          class="ap-log-item"
          :data-testid="`sim-log-${entry.status}`"
        >
          <span class="ap-log-time">{{ entry.timestamp }}</span>
          <div class="ap-log-body">
            <div class="ap-row-between ap-wrap">
              <strong>{{ entry.title }}</strong>
              <span
                class="ap-pill"
                :class="
                  entry.status === 'confirmed'
                    ? 'ap-pill-ok'
                    : entry.status === 'blocked'
                      ? 'ap-pill-danger'
                      : entry.status === 'cancelled'
                        ? 'ap-pill-neutral'
                        : 'ap-pill-warn'
                "
              >
                {{ entry.status }} · #{{ entry.attempt }}
              </span>
            </div>
            <p class="ap-small ap-muted">{{ entry.detail }}</p>
          </div>
        </li>
      </ul>
    </section>
  </section>
</template>

<style scoped>
.ap-root {
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 1.25rem;
  max-width: 1400px;
  margin: 0 auto;
  color: var(--color-text, #1f2937);
}

.ap-banner {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  padding: 0.85rem 1rem;
  border: 1px solid #d97706;
  border-radius: var(--radius-lg, 12px);
  background: color-mix(in srgb, #f59e0b 12%, var(--color-bg-elevated, #ffffff));
}

.ap-banner-main {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 0.5rem;
}

.ap-banner-note {
  margin: 0;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #535c69);
}

.ap-badge,
.ap-pill {
  display: inline-flex;
  align-items: center;
  padding: 0.18rem 0.55rem;
  border-radius: var(--radius-full, 999px);
  font-size: var(--text-xs, 0.75rem);
  font-weight: 600;
  white-space: nowrap;
}

.ap-badge-warn,
.ap-pill-warn {
  background: #fef3c7;
  color: #92400e;
}

.ap-badge-neutral,
.ap-pill-neutral {
  background: var(--color-bg-subtle, #eef2f6);
  color: var(--color-text-muted, #475569);
}

.ap-pill-ok {
  background: #dcfce7;
  color: #166534;
}

.ap-pill-info {
  background: #dbeafe;
  color: #1e40af;
}

.ap-pill-danger {
  background: #fee2e2;
  color: #991b1b;
}

.ap-header {
  display: flex;
  flex-wrap: wrap;
  justify-content: space-between;
  align-items: flex-start;
  gap: 0.75rem;
}

.ap-title {
  margin: 0;
  font-size: var(--text-2xl, 1.5rem);
  line-height: 1.25;
}

.ap-subtitle {
  margin: 0.25rem 0 0;
  color: var(--color-text-muted, #535c69);
  font-size: var(--text-sm, 0.875rem);
}

.ap-concepts {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0.75rem;
}

.ap-concept-card {
  display: flex;
  flex-direction: column;
  gap: 0.2rem;
  padding: 0.75rem 0.9rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-elevated, #ffffff);
  font-size: var(--text-xs, 0.75rem);
}

.ap-concept-card span {
  color: var(--color-text-muted, #535c69);
}

.ap-tabs {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.ap-tab {
  min-height: 38px;
  padding: 0.45rem 0.95rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-elevated, #ffffff);
  color: var(--color-text, #1f2937);
  font-weight: 600;
  cursor: pointer;
}

.ap-tab.is-active {
  border-color: var(--color-action-primary, #2563eb);
  background: color-mix(in srgb, var(--color-action-primary, #2563eb) 10%, var(--color-bg-elevated, #ffffff));
  color: var(--color-action-primary, #1d4ed8);
}

.ap-panel {
  display: flex;
  flex-direction: column;
  gap: 1rem;
}

.ap-card {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 1rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-lg, 12px);
  background: var(--color-bg-elevated, #ffffff);
}

.ap-section-title {
  margin: 0;
  font-size: 1.05rem;
}

.ap-subsection-title {
  margin: 0.35rem 0 0;
  font-size: var(--text-sm, 0.875rem);
}

.ap-template-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 0.75rem;
}

.ap-template-item {
  display: flex;
  flex-direction: column;
  gap: 0.35rem;
  padding: 0.75rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-subtle, #f8fafc);
}

.ap-split {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1.2fr);
  gap: 1rem;
  align-items: start;
}

.ap-instance-list,
.ap-steps-vertical,
.ap-log-list,
.ap-eval-list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
}

.ap-instance-btn {
  width: 100%;
  text-align: left;
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  padding: 0.75rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-md, 10px);
  background: var(--color-bg-elevated, #ffffff);
  color: inherit;
  cursor: pointer;
}

.ap-instance-btn.is-selected {
  border-color: var(--color-action-primary, #2563eb);
  background: color-mix(in srgb, var(--color-action-primary, #2563eb) 7%, var(--color-bg-elevated, #ffffff));
}

.ap-step-item {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  padding: 0.7rem 0.85rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-left: 4px solid var(--color-border-strong, #cbd5e1);
  border-radius: var(--radius-md, 10px);
}

.ap-step-item.is-done {
  border-left-color: #16a34a;
}

.ap-step-item.is-current {
  border-left-color: #2563eb;
}

.ap-step-item.is-blocked_missing_assignee,
.ap-step-item.is-blocked_integration {
  border-left-color: #dc2626;
}

.ap-alert {
  padding: 0.7rem 0.85rem;
  border-radius: var(--radius-md, 10px);
  font-size: var(--text-sm, 0.875rem);
}

.ap-alert-danger {
  border: 1px solid #ef4444;
  background: #fef2f2;
  color: #7f1d1d;
}

.ap-alert-warn {
  border: 1px solid #f59e0b;
  background: #fffbeb;
  color: #78350f;
}

.ap-proposal {
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
  padding: 0.85rem;
  border: 1px dashed var(--color-action-primary, #2563eb);
  border-radius: var(--radius-md, 10px);
  background: color-mix(in srgb, var(--color-action-primary, #2563eb) 6%, var(--color-bg-elevated, #ffffff));
}

.ap-eval-item {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  padding: 0.7rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-md, 10px);
}

.ap-eval-item.has-warning {
  border-color: #ef4444;
}

.ap-table-wrap {
  overflow-x: auto;
}

.ap-table {
  width: 100%;
  border-collapse: collapse;
  font-size: var(--text-sm, 0.875rem);
}

.ap-table th,
.ap-table td {
  text-align: left;
  vertical-align: top;
  padding: 0.65rem 0.6rem;
  border-bottom: 1px solid var(--color-border, #dfe5ec);
}

.ap-table tr.is-selected {
  background: color-mix(in srgb, var(--color-action-primary, #2563eb) 6%, var(--color-bg-elevated, #ffffff));
}

.ap-link-btn {
  padding: 0;
  border: none;
  background: none;
  color: var(--color-link, #1d4ed8);
  font-weight: 600;
  text-align: left;
  cursor: pointer;
}

.ap-compact-list {
  margin: 0.2rem 0;
  padding-left: 1.15rem;
}

.ap-effect-line {
  margin-top: 0.2rem;
  font-weight: 500;
}

.ap-form {
  display: flex;
  flex-direction: column;
  gap: 0.65rem;
}

.ap-form-row {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 0.65rem;
}

.ap-field {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  font-size: var(--text-xs, 0.75rem);
  font-weight: 600;
}

.ap-fieldset {
  margin: 0;
  padding: 0.65rem;
  border: 1px solid var(--color-border, #dfe5ec);
  border-radius: var(--radius-md, 10px);
  display: flex;
  flex-direction: column;
  gap: 0.55rem;
}

.ap-fieldset legend {
  padding: 0 0.35rem;
  font-size: var(--text-xs, 0.75rem);
  font-weight: 700;
}

.ap-input {
  min-height: 36px;
  padding: 0.4rem 0.6rem;
  border: 1px solid var(--color-border-strong, #cbd5e1);
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-elevated, #ffffff);
  color: var(--color-text, #1f2937);
  font: inherit;
  font-weight: 400;
}

.ap-select-compact {
  min-width: 170px;
}

.ap-checkbox {
  display: inline-flex;
  align-items: center;
  gap: 0.45rem;
  font-size: var(--text-sm, 0.875rem);
  align-self: end;
  min-height: 36px;
}

.ap-btn {
  min-height: 36px;
  padding: 0.45rem 0.9rem;
  border-radius: var(--radius-md, 8px);
  font-size: var(--text-sm, 0.875rem);
  font-weight: 600;
  cursor: pointer;
}

.ap-btn:disabled {
  opacity: 0.5;
  cursor: not-allowed;
}

.ap-btn-primary {
  border: 1px solid var(--color-action-primary, #2563eb);
  background: var(--color-action-primary, #2563eb);
  color: var(--color-text-on-accent, #ffffff);
}

.ap-btn-secondary {
  border: 1px solid var(--color-border-strong, #cbd5e1);
  background: var(--color-bg-elevated, #ffffff);
  color: var(--color-text, #1f2937);
}

.ap-btn:focus-visible,
.ap-tab:focus-visible,
.ap-input:focus-visible,
.ap-instance-btn:focus-visible,
.ap-link-btn:focus-visible {
  outline: 2px solid var(--color-focus-ring, #2563eb);
  outline-offset: 2px;
}

.ap-action-bar,
.ap-inline-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;
}

.ap-row-between {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 0.5rem;
}

.ap-wrap {
  flex-wrap: wrap;
}

.ap-meta-row {
  display: flex;
  flex-wrap: wrap;
  gap: 0.75rem;
}

.ap-log-item {
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  gap: 0.6rem;
  padding: 0.55rem 0.65rem;
  border-radius: var(--radius-md, 8px);
  background: var(--color-bg-subtle, #f8fafc);
  font-size: var(--text-sm, 0.875rem);
}

.ap-log-time {
  font-variant-numeric: tabular-nums;
  font-size: var(--text-xs, 0.75rem);
  color: var(--color-text-muted, #535c69);
}

.ap-log-body p {
  margin: 0.15rem 0 0;
}

.ap-details summary {
  cursor: pointer;
  color: var(--color-text-muted, #535c69);
}

.ap-muted {
  color: var(--color-text-muted, #535c69);
}

.ap-small {
  font-size: var(--text-xs, 0.75rem);
}

.ap-danger-text {
  color: #b91c1c;
}

.ap-ok-text {
  color: #166534;
}

.ap-text-left {
  text-align: left;
}

@media (max-width: 768px) {
  .ap-root {
    padding: 0.75rem;
  }

  .ap-concepts,
  .ap-template-grid,
  .ap-split,
  .ap-form-row {
    grid-template-columns: 1fr;
  }

  .ap-btn,
  .ap-tab,
  .ap-input,
  .ap-instance-btn {
    min-height: 44px;
  }

  /* Keep status and owner clearly visible on mobile cards */
  .ap-table thead {
    display: none;
  }

  .ap-table,
  .ap-table tbody,
  .ap-table tr,
  .ap-table td {
    display: block;
    width: 100%;
  }

  .ap-table tr {
    margin-bottom: 0.75rem;
    border: 1px solid var(--color-border, #dfe5ec);
    border-radius: var(--radius-md, 10px);
    padding: 0.5rem;
  }

  .ap-table td {
    border-bottom: none;
    padding: 0.3rem 0.25rem;
  }

  .ap-table td::before {
    content: attr(data-label) ': ';
    font-weight: 700;
    color: var(--color-text-muted, #535c69);
    font-size: var(--text-xs, 0.75rem);
  }
}
</style>
