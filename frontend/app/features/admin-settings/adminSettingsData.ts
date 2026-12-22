export const PROTOTYPE_SETTINGS_BANNER =
  'Макет · демо-данные / не меняет реальные настройки'

export const REDACTED_FIELD_LABEL = 'Скрыто политикой безопасности'

export type AdminSettingsView = 'settings' | 'audit'
export type SettingGroupId = 'profile' | 'locale' | 'security'
export type DemoRoleId = 'admin' | 'manager'
export type AuditResult = 'success' | 'denied' | 'warning'
export type AuditObjectType =
  | 'company_profile'
  | 'locale'
  | 'security'
  | 'access_policy'
  | 'integration'

export type SettingScope =
  | 'company'
  | 'company_and_branches'
  | 'security_boundary'

export interface SettingFieldOption {
  readonly value: string
  readonly label: string
}

export interface SettingFieldDefinition {
  readonly id: string
  readonly groupId: SettingGroupId
  readonly key: string
  readonly label: string
  readonly description: string
  readonly kind: 'text' | 'select' | 'switch' | 'number' | 'secret'
  readonly initialValue: string
  readonly options?: readonly SettingFieldOption[]
  readonly min?: number
  readonly max?: number
  readonly unit?: string
  readonly scope: SettingScope
  readonly scopeLabel: string
  readonly personalContrast?: string
  readonly sensitive?: boolean
}

export interface SettingGroupDefinition {
  readonly id: SettingGroupId
  readonly title: string
  readonly subtitle: string
  readonly description: string
  readonly scopeLabel: string
  readonly objectType: AuditObjectType
  readonly adminOnly?: boolean
}

export interface AuditFieldChange {
  readonly fieldKey: string
  readonly label: string
  readonly before: string
  readonly after: string
  readonly sensitive?: boolean
}

export interface AuditLogEntry {
  readonly id: string
  readonly timestamp: string
  readonly actorId: string
  readonly actorName: string
  readonly actorRole: string
  readonly objectType: AuditObjectType
  readonly objectLabel: string
  readonly objectId: string
  readonly action: string
  readonly result: AuditResult
  readonly summary: string
  readonly scopeLabel: string
  readonly changes: readonly AuditFieldChange[]
  readonly detailsNote?: string
}

export interface AuditFilters {
  query: string
  dateFrom: string
  dateTo: string
  actor: string
  objectType: '' | AuditObjectType
  result: '' | AuditResult
}

export interface SettingConsequence {
  readonly area: string
  readonly message: string
  readonly severity: 'info' | 'warning'
}

export interface RoleCapabilities {
  readonly roleId: DemoRoleId
  readonly roleLabel: string
  readonly badgeLabel: string
  readonly actorName: string
  readonly canEditSettings: boolean
  readonly canViewSecurityGroup: boolean
  readonly canViewAudit: boolean
  readonly canInspectDetails: boolean
  readonly summary: string
}

export const ROLE_CAPABILITIES: Readonly<Record<DemoRoleId, RoleCapabilities>> = {
  admin: {
    roleId: 'admin',
    roleLabel: 'Администратор компании',
    badgeLabel: 'Полный доступ',
    actorName: 'Елена Соколова',
    canEditSettings: true,
    canViewSecurityGroup: true,
    canViewAudit: true,
    canInspectDetails: true,
    summary:
      'Можно редактировать общие параметры компании и просматривать журнал изменений. Закрытые секреты остаются скрытыми даже для администратора.',
  },
  manager: {
    roleId: 'manager',
    roleLabel: 'Менеджер',
    badgeLabel: 'Только чтение',
    actorName: 'Дмитрий Орлов',
    canEditSettings: false,
    canViewSecurityGroup: false,
    canViewAudit: false,
    canInspectDetails: false,
    summary:
      'Общие настройки компании доступны только для просмотра без изменения. Раздел безопасности и журнал аудита закрыты политикой доступа (403 в макете).',
  },
}

export const SETTING_GROUPS: readonly SettingGroupDefinition[] = [
  {
    id: 'profile',
    title: 'Профиль компании',
    subtitle: 'Реквизиты, отображаемое имя и контакты организации',
    description:
      'Параметры применяются к заголовкам документов, письмам и интерфейсу всех сотрудников компании.',
    scopeLabel: 'Вся компания',
    objectType: 'company_profile',
  },
  {
    id: 'locale',
    title: 'Локаль и время',
    subtitle: 'Часовой пояс, язык по умолчанию, форматы дат и валюты',
    description:
      'Значения по умолчанию для новых сотрудников, системных уведомлений, дедлайнов и отчётных периодов. Личные предпочтения сотрудника хранятся отдельно.',
    scopeLabel: 'Компания и филиалы',
    objectType: 'locale',
  },
  {
    id: 'security',
    title: 'Безопасность',
    subtitle: '2FA, сессии, хранение аудита и закрытые ключи',
    description:
      'Политики доступа и защиты учётных записей. Секретные ключи и токены никогда не отображаются открытым текстом.',
    scopeLabel: 'Граница безопасности',
    objectType: 'security',
    adminOnly: true,
  },
]

export const INITIAL_SETTING_FIELDS: readonly SettingFieldDefinition[] = [
  {
    id: 'company-name',
    groupId: 'profile',
    key: 'company_display_name',
    label: 'Название компании',
    description: 'Отображается в шапке рабочей области, письмах и печатных формах.',
    kind: 'text',
    initialValue: 'ООО «Северный Вектор»',
    scope: 'company',
    scopeLabel: 'Вся компания',
  },
  {
    id: 'company-domain',
    groupId: 'profile',
    key: 'primary_domain',
    label: 'Основной домен',
    description: 'Используется в корпоративных ссылках приглашений и подписях уведомлений.',
    kind: 'text',
    initialValue: 'vector.demo.flexcrm.local',
    scope: 'company',
    scopeLabel: 'Вся компания',
  },
  {
    id: 'support-email',
    groupId: 'profile',
    key: 'support_email',
    label: 'Почта поддержки компании',
    description: 'Адрес для вопросов сотрудников по доступу и работе с CRM.',
    kind: 'text',
    initialValue: 'help@vector.demo.test',
    scope: 'company',
    scopeLabel: 'Вся компания',
  },
  {
    id: 'timezone',
    groupId: 'locale',
    key: 'timezone',
    label: 'Часовой пояс компании',
    description: 'Базовая зона для SLA, ежедневных дайджестов, границ отчётных суток и расписаний.',
    kind: 'select',
    initialValue: 'Europe/Moscow',
    options: [
      { value: 'Europe/Moscow', label: 'Москва (UTC+03:00)' },
      { value: 'Europe/Samara', label: 'Самара (UTC+04:00)' },
      { value: 'Asia/Yekaterinburg', label: 'Екатеринбург (UTC+05:00)' },
      { value: 'Asia/Novosibirsk', label: 'Новосибирск (UTC+07:00)' },
      { value: 'Asia/Vladivostok', label: 'Владивосток (UTC+10:00)' },
      { value: 'UTC', label: 'UTC (UTC+00:00)' },
    ],
    scope: 'company_and_branches',
    scopeLabel: 'Компания и филиалы',
    personalContrast: 'Личный часовой пояс в профиле сотрудника задаётся отдельно.',
  },
  {
    id: 'default-locale',
    groupId: 'locale',
    key: 'default_locale',
    label: 'Язык интерфейса по умолчанию',
    description: 'Применяется к новым приглашённым пользователям и системным письмам.',
    kind: 'select',
    initialValue: 'ru-RU',
    options: [
      { value: 'ru-RU', label: 'Русский (ru-RU)' },
      { value: 'en-US', label: 'English (en-US)' },
      { value: 'kk-KZ', label: 'Қазақша (kk-KZ)' },
    ],
    scope: 'company',
    scopeLabel: 'Вся компания',
    personalContrast: 'Персональный выбор языка пользователя имеет приоритет.',
  },
  {
    id: 'date-format',
    groupId: 'locale',
    key: 'date_format',
    label: 'Формат даты',
    description: 'Единое отображение дат в таблицах, документах и выгрузках.',
    kind: 'select',
    initialValue: 'DD.MM.YYYY',
    options: [
      { value: 'DD.MM.YYYY', label: 'ДД.ММ.ГГГГ (23.12.2026)' },
      { value: 'YYYY-MM-DD', label: 'ГГГГ-ММ-ДД (2026-12-23)' },
      { value: 'DD/MM/YYYY', label: 'ДД/ММ/ГГГГ (23/12/2026)' },
    ],
    scope: 'company_and_branches',
    scopeLabel: 'Компания и филиалы',
  },
  {
    id: 'default-currency',
    groupId: 'locale',
    key: 'default_currency',
    label: 'Валюта по умолчанию',
    description: 'Используется при создании новых сделок, коммерческих предложений и отчётов.',
    kind: 'select',
    initialValue: 'RUB',
    options: [
      { value: 'RUB', label: 'Российский рубль (RUB)' },
      { value: 'KZT', label: 'Казахстанский тенге (KZT)' },
      { value: 'USD', label: 'Доллар США (USD)' },
    ],
    scope: 'company',
    scopeLabel: 'Вся компания',
  },
  {
    id: 'require-mfa',
    groupId: 'security',
    key: 'require_mfa_admins',
    label: 'Обязательная 2FA для администраторов',
    description: 'Блокирует вход в раздел управления без подтверждённого второго фактора.',
    kind: 'switch',
    initialValue: 'true',
    scope: 'security_boundary',
    scopeLabel: 'Граница безопасности',
  },
  {
    id: 'session-timeout',
    groupId: 'security',
    key: 'session_timeout_minutes',
    label: 'Тайм-аут неактивной сессии',
    description: 'Через сколько минут бездействия потребуется повторная проверка входа.',
    kind: 'number',
    initialValue: '60',
    min: 15,
    max: 480,
    unit: 'мин',
    scope: 'security_boundary',
    scopeLabel: 'Граница безопасности',
  },
  {
    id: 'audit-retention',
    groupId: 'security',
    key: 'audit_retention_days',
    label: 'Срок хранения журнала аудита',
    description: 'Минимальная глубина доступной истории изменений в днях.',
    kind: 'number',
    initialValue: '365',
    min: 90,
    max: 1825,
    unit: 'дн.',
    scope: 'security_boundary',
    scopeLabel: 'Граница безопасности',
  },
  {
    id: 'manager-csv-export',
    groupId: 'security',
    key: 'allow_manager_csv_export',
    label: 'Разрешить экспорт CSV менеджерам',
    description: 'Управляет правом выгрузки списков контактов и сделок для роли «Менеджер».',
    kind: 'switch',
    initialValue: 'false',
    scope: 'security_boundary',
    scopeLabel: 'Граница безопасности',
  },
  {
    id: 'sso-secret',
    groupId: 'security',
    key: 'sso_client_secret',
    label: 'SSO Client Secret',
    description: 'Закрытый ключ федерации входа. Значение недоступно для чтения в интерфейсе.',
    kind: 'secret',
    initialValue: REDACTED_FIELD_LABEL,
    scope: 'security_boundary',
    scopeLabel: 'Граница безопасности',
    sensitive: true,
  },
  {
    id: 'webhook-secret',
    groupId: 'security',
    key: 'webhook_signing_secret',
    label: 'Секрет подписи вебхуков',
    description: 'Используется для проверки HMAC-подписи исходящих событий. Скрыт в деталях и логах.',
    kind: 'secret',
    initialValue: REDACTED_FIELD_LABEL,
    scope: 'security_boundary',
    scopeLabel: 'Граница безопасности',
    sensitive: true,
  },
]

export const AUDIT_OBJECT_OPTIONS: readonly { value: '' | AuditObjectType; label: string }[] = [
  { value: '', label: 'Все объекты' },
  { value: 'company_profile', label: 'Профиль компании' },
  { value: 'locale', label: 'Локаль и время' },
  { value: 'security', label: 'Безопасность' },
  { value: 'access_policy', label: 'Политика доступа' },
  { value: 'integration', label: 'Интеграции' },
]

export const AUDIT_RESULT_OPTIONS: readonly { value: '' | AuditResult; label: string }[] = [
  { value: '', label: 'Любой результат' },
  { value: 'success', label: 'Успешно' },
  { value: 'warning', label: 'Предупреждение' },
  { value: 'denied', label: 'Отказано' },
]

export const INITIAL_AUDIT_ENTRIES: readonly AuditLogEntry[] = [
  {
    id: 'aud-1006',
    timestamp: '2026-12-22T14:22:00Z',
    actorId: 'usr-sokolova',
    actorName: 'Елена Соколова',
    actorRole: 'Администратор компании',
    objectType: 'security',
    objectLabel: 'Безопасность',
    objectId: 'sec-policy-main',
    action: 'Ротация ключа подписи вебхуков',
    result: 'success',
    summary: 'Обновлён закрытый секрет подписи исходящих событий без раскрытия значения.',
    scopeLabel: 'Граница безопасности',
    changes: [
      {
        fieldKey: 'webhook_signing_secret',
        label: 'Секрет подписи вебхуков',
        before: REDACTED_FIELD_LABEL,
        after: REDACTED_FIELD_LABEL,
        sensitive: true,
      },
      {
        fieldKey: 'secret_rotation_reason',
        label: 'Причина операции',
        before: '—',
        after: 'Плановая ротация раз в квартал',
      },
    ],
    detailsNote: 'Секретные поля замаскированы и в карточке сравнения, и в выгрузке.',
  },
  {
    id: 'aud-1005',
    timestamp: '2026-12-21T11:05:00Z',
    actorId: 'usr-orlov',
    actorName: 'Дмитрий Орлов',
    actorRole: 'Менеджер',
    objectType: 'access_policy',
    objectLabel: 'Политика доступа',
    objectId: 'policy-export-csv',
    action: 'Попытка изменить разрешение экспорта CSV',
    result: 'denied',
    summary: 'Недостаточно прав для изменения политики безопасности компании.',
    scopeLabel: 'Граница безопасности',
    changes: [
      {
        fieldKey: 'allow_manager_csv_export',
        label: 'Разрешить экспорт CSV менеджерам',
        before: 'Выключено',
        after: 'Запрос отклонён',
      },
    ],
    detailsNote: 'Сработала проверка роли на границе администрирования (403).',
  },
  {
    id: 'aud-1004',
    timestamp: '2026-12-19T09:40:00Z',
    actorId: 'usr-sokolova',
    actorName: 'Елена Соколова',
    actorRole: 'Администратор компании',
    objectType: 'locale',
    objectLabel: 'Локаль и время',
    objectId: 'locale-default',
    action: 'Обновлён формат даты компании',
    result: 'success',
    summary: 'Единый формат отображения дат приведён к стандарту отчётности.',
    scopeLabel: 'Компания и филиалы',
    changes: [
      {
        fieldKey: 'date_format',
        label: 'Формат даты',
        before: 'ГГГГ-ММ-ДД (2026-12-23)',
        after: 'ДД.ММ.ГГГГ (23.12.2026)',
      },
    ],
  },
  {
    id: 'aud-1003',
    timestamp: '2026-12-17T16:18:00Z',
    actorId: 'usr-volkova',
    actorName: 'Анна Волкова',
    actorRole: 'Аудитор безопасности',
    objectType: 'security',
    objectLabel: 'Безопасность',
    objectId: 'sec-sso-main',
    action: 'Проверка SSO-подключения',
    result: 'warning',
    summary: 'Сертификат провайдера входа истекает через 14 дней.',
    scopeLabel: 'Граница безопасности',
    changes: [
      {
        fieldKey: 'sso_client_secret',
        label: 'SSO Client Secret',
        before: REDACTED_FIELD_LABEL,
        after: REDACTED_FIELD_LABEL,
        sensitive: true,
      },
      {
        fieldKey: 'sso_cert_status',
        label: 'Статус сертификата',
        before: 'Действителен',
        after: 'Скоро истекает (14 дн.)',
      },
    ],
    detailsNote: 'Закрытый ключ SSO недоступен для просмотра даже в карточке предупреждения.',
  },
  {
    id: 'aud-1002',
    timestamp: '2026-12-14T13:12:00Z',
    actorId: 'usr-sokolova',
    actorName: 'Елена Соколова',
    actorRole: 'Администратор компании',
    objectType: 'company_profile',
    objectLabel: 'Профиль компании',
    objectId: 'company-profile-main',
    action: 'Обновлена почта поддержки',
    result: 'success',
    summary: 'Изменён контактный адрес поддержки для внутренних уведомлений.',
    scopeLabel: 'Вся компания',
    changes: [
      {
        fieldKey: 'support_email',
        label: 'Почта поддержки компании',
        before: 'support@old-vector.demo.test',
        after: 'help@vector.demo.test',
      },
    ],
  },
  {
    id: 'aud-1001',
    timestamp: '2026-12-10T08:30:00Z',
    actorId: 'usr-system',
    actorName: 'Система безопасности',
    actorRole: 'Системный сервис',
    objectType: 'integration',
    objectLabel: 'Интеграции',
    objectId: 'int-webhook-crm',
    action: 'Автоматическая проверка срока хранения журнала',
    result: 'success',
    summary: 'Подтверждена политика хранения записей аудита в течение 365 дней.',
    scopeLabel: 'Граница безопасности',
    changes: [
      {
        fieldKey: 'audit_retention_days',
        label: 'Срок хранения журнала аудита',
        before: '180 дн.',
        after: '365 дн.',
      },
    ],
  },
]

const SENSITIVE_KEY_PATTERN = /(secret|token|password|api_?key|private_?key|hash)/i

export function isSensitiveFieldKey(key: string): boolean {
  return SENSITIVE_KEY_PATTERN.test(key)
}

export function sanitizeAuditValue(
  key: string,
  value: string,
  sensitive?: boolean,
): string {
  if (sensitive || isSensitiveFieldKey(key)) {
    return REDACTED_FIELD_LABEL
  }
  return value
}

export function sanitizeAuditChange(change: AuditFieldChange): AuditFieldChange {
  const isSensitive = Boolean(change.sensitive || isSensitiveFieldKey(change.fieldKey))
  if (!isSensitive) return change
  return {
    ...change,
    sensitive: true,
    before: REDACTED_FIELD_LABEL,
    after: REDACTED_FIELD_LABEL,
  }
}

export function getRoleCapabilities(role: DemoRoleId): RoleCapabilities {
  return ROLE_CAPABILITIES[role]
}

export function createInitialSettingValues(): Record<string, string> {
  const map: Record<string, string> = {}
  for (const field of INITIAL_SETTING_FIELDS) {
    map[field.key] = field.sensitive ? REDACTED_FIELD_LABEL : field.initialValue
  }
  return map
}

export function createInitialAuditEntries(): AuditLogEntry[] {
  return INITIAL_AUDIT_ENTRIES.map((entry) => ({
    ...entry,
    changes: entry.changes.map(sanitizeAuditChange),
  }))
}

export function formatSettingDisplayValue(
  field: SettingFieldDefinition,
  rawValue: string,
): string {
  if (field.sensitive || isSensitiveFieldKey(field.key)) {
    return REDACTED_FIELD_LABEL
  }
  if (field.kind === 'switch') {
    return rawValue === 'true' ? 'Включено' : 'Выключено'
  }
  if (field.kind === 'select') {
    const matched = field.options?.find((opt) => opt.value === rawValue)
    return matched ? matched.label : rawValue
  }
  if (field.kind === 'number') {
    return field.unit ? `${rawValue} ${field.unit}` : rawValue
  }
  return rawValue || '—'
}

export function buildSettingConsequences(
  fieldKey: string,
  beforeValue: string,
  afterValue: string,
): SettingConsequence[] {
  if (beforeValue === afterValue) return []

  switch (fieldKey) {
    case 'timezone':
      return [
        {
          area: 'Уведомления и дайджесты',
          message:
            'Время отправки утренних сводок и тихих часов сдвинется относительно новой зоны компании.',
          severity: 'warning',
        },
        {
          area: 'Сроки задач и SLA',
          message:
            'Дедлайны без явно указанного часового пояса будут отображаться и рассчитываться по новой зоне.',
          severity: 'warning',
        },
        {
          area: 'Отчётные сутки',
          message:
            'Граница дня в аналитических отчётах и фильтрах журнала аудита сместится для всех сотрудников без личного переопределения.',
          severity: 'info',
        },
      ]
    case 'default_locale':
      return [
        {
          area: 'Новые приглашения',
          message:
            'Системные письма и первый экран новых сотрудников будут открываться на выбранном языке.',
          severity: 'info',
        },
        {
          area: 'Личные настройки',
          message:
            'У действующих пользователей с уже выбранным личным языком интерфейс не изменится.',
          severity: 'info',
        },
      ]
    case 'date_format':
      return [
        {
          area: 'Таблицы и документы',
          message: 'Изменится формат даты в списках сделок, задач и печатных формах.',
          severity: 'info',
        },
      ]
    case 'default_currency':
      return [
        {
          area: 'Новые сделки и КП',
          message: 'Существующие договоры сохранят исходную валюту; обновится только значение по умолчанию.',
          severity: 'warning',
        },
      ]
    case 'require_mfa_admins':
      return [
        {
          area: 'Доступ администраторов',
          message:
            afterValue === 'true'
              ? 'Администраторам без настроенной 2FA потребуется подключить второй фактор при следующем входе.'
              : 'Ослабление политики безопасности зафиксируется в журнале с высоким приоритетом.',
          severity: 'warning',
        },
      ]
    case 'session_timeout_minutes':
      return [
        {
          area: 'Активные сессии',
          message:
            'После истечения указанного интервала бездействия потребуется повторная аутентификация.',
          severity: 'info',
        },
      ]
    case 'allow_manager_csv_export':
      return [
        {
          area: 'Защита данных',
          message:
            afterValue === 'true'
              ? 'Роль «Менеджер» сможет выгружать разрешённые поля в CSV; закрытые поля останутся исключёнными.'
              : 'Выгрузка CSV для роли «Менеджер» будет заблокирована.',
          severity: 'warning',
        },
      ]
    case 'audit_retention_days':
      return [
        {
          area: 'Хранение истории',
          message:
            'Глубина доступного архива журнала изменений обновится согласно новому сроку.',
          severity: 'info',
        },
      ]
    default:
      return [
        {
          area: 'Отображение в компании',
          message: 'Обновится значение для всей компании после подтверждения в макете.',
          severity: 'info',
        },
      ]
  }
}

export function filterSettingGroups(
  groups: readonly SettingGroupDefinition[],
  fields: readonly SettingFieldDefinition[],
  query: string,
  canViewSecurityGroup: boolean,
): { group: SettingGroupDefinition; fields: SettingFieldDefinition[]; restricted: boolean }[] {
  const normalized = query.trim().toLowerCase()
  const results: {
    group: SettingGroupDefinition
    fields: SettingFieldDefinition[]
    restricted: boolean
  }[] = []

  for (const group of groups) {
    const restricted = Boolean(group.adminOnly && !canViewSecurityGroup)
    const groupFields = fields.filter((f) => f.groupId === group.id)

    if (!normalized) {
      results.push({ group, fields: restricted ? [] : groupFields, restricted })
      continue
    }

    const groupMatch =
      group.title.toLowerCase().includes(normalized) ||
      group.subtitle.toLowerCase().includes(normalized) ||
      group.description.toLowerCase().includes(normalized) ||
      group.scopeLabel.toLowerCase().includes(normalized)

    if (restricted) {
      if (groupMatch) {
        results.push({ group, fields: [], restricted: true })
      }
      continue
    }

    const fieldMatches = groupFields.filter(
      (f) =>
        f.label.toLowerCase().includes(normalized) ||
        f.description.toLowerCase().includes(normalized) ||
        f.key.toLowerCase().includes(normalized) ||
        f.scopeLabel.toLowerCase().includes(normalized),
    )

    const matchingFields =
      fieldMatches.length > 0 ? fieldMatches : groupMatch ? groupFields : []

    if (matchingFields.length > 0) {
      results.push({ group, fields: matchingFields, restricted: false })
    }
  }

  return results
}

export function filterAuditEntries(
  entries: readonly AuditLogEntry[],
  filters: AuditFilters,
): AuditLogEntry[] {
  const query = filters.query.trim().toLowerCase()

  return entries.filter((entry) => {
    const day = entry.timestamp.slice(0, 10)
    if (filters.dateFrom && day < filters.dateFrom) return false
    if (filters.dateTo && day > filters.dateTo) return false
    if (filters.actor && entry.actorName !== filters.actor) return false
    if (filters.objectType && entry.objectType !== filters.objectType) return false
    if (filters.result && entry.result !== filters.result) return false

    if (!query) return true

    const safeChangesText = entry.changes
      .map((change) => {
        const sanitized = sanitizeAuditChange(change)
        return `${sanitized.label} ${sanitized.before} ${sanitized.after}`
      })
      .join(' ')

    const haystack = [
      entry.action,
      entry.summary,
      entry.actorName,
      entry.actorRole,
      entry.objectLabel,
      entry.objectId,
      entry.scopeLabel,
      entry.detailsNote ?? '',
      safeChangesText,
    ]
      .join(' ')
      .toLowerCase()

    return haystack.includes(query)
  })
}

export function formatAuditTimestamp(iso: string): string {
  const match = /^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/.exec(iso)
  if (!match) return iso
  const [, year, month, day, hour, minute] = match
  return `${day}.${month}.${year} ${hour}:${minute} UTC`
}

export function resultLabel(result: AuditResult): string {
  if (result === 'success') return 'Успешно'
  if (result === 'warning') return 'Предупреждение'
  return 'Отказано'
}

export function resultTagType(result: AuditResult): 'success' | 'warning' | 'error' {
  if (result === 'success') return 'success'
  if (result === 'warning') return 'warning'
  return 'error'
}

export function createDemoAuditEntry(params: {
  id: string
  timestamp: string
  role: RoleCapabilities
  group: SettingGroupDefinition
  changes: AuditFieldChange[]
}): AuditLogEntry {
  const sanitizedChanges = params.changes.map(sanitizeAuditChange)
  const changedLabels = sanitizedChanges.map((c) => c.label).join(', ')
  return {
    id: params.id,
    timestamp: params.timestamp,
    actorId: params.role.roleId === 'admin' ? 'usr-sokolova' : 'usr-orlov',
    actorName: params.role.actorName,
    actorRole: params.role.roleLabel,
    objectType: params.group.objectType,
    objectLabel: params.group.title,
    objectId: `demo-${params.group.id}`,
    action: `Изменение настроек: ${params.group.title}`,
    result: 'success',
    summary: `Локально сохранено (${sanitizedChanges.length}): ${changedLabels}.`,
    scopeLabel: params.group.scopeLabel,
    changes: sanitizedChanges,
    detailsNote:
      'Запись создана в локальном макете без сетевых запросов и не затрагивает сервер.',
  }
}
