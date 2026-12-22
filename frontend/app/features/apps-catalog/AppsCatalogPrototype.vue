<script lang="ts">
export const APPS_PROTOTYPE_MARKER_LABEL =
  'Макет · демо-данные / не подключает внешние приложения'

export type AppsTab = 'catalog' | 'connected' | 'integrations'

export type AppCategory =
  | 'accounting'
  | 'communications'
  | 'analytics'
  | 'logistics'
  | 'documents'

export type AppConnectionStatus =
  | 'available'
  | 'active'
  | 'missing_permission'
  | 'expired_access'
  | 'disconnected'

export type PermissionArea =
  | 'crm'
  | 'messenger'
  | 'finance'
  | 'documents'
  | 'analytics'
  | 'storage'
  | 'audit'

export type AccessLevel = 'read' | 'write'
export type RiskLevel = 'standard' | 'sensitive'

export interface AppPermission {
  readonly code: string
  readonly area: PermissionArea
  readonly label: string
  readonly accessLevel: AccessLevel
  readonly riskLevel: RiskLevel
  readonly required: boolean
  granted: boolean
}

export interface IntegrationFieldMapping {
  readonly id: string
  readonly externalField: string
  readonly internalField: string
  readonly direction: 'inbound' | 'outbound' | 'bidirectional'
  readonly status: 'ok' | 'warning' | 'blocked'
  readonly note?: string
}

export interface IntegrationErrorEntry {
  readonly id: string
  readonly code: string
  readonly occurredAt: string
  readonly message: string
  readonly severity: 'error' | 'warning'
  resolved: boolean
}

export interface DemoAppRecord {
  readonly id: string
  readonly name: string
  readonly vendor: string
  readonly version: string
  readonly category: AppCategory
  readonly icon: string
  readonly description: string
  readonly purpose: string
  readonly dependentModules: readonly string[]
  readonly disconnectImpact: string
  readonly secretLabel: string | null
  readonly secretMask: string | null
  readonly secretUpdatedAt: string | null
  readonly fieldMappings: readonly IntegrationFieldMapping[]
  installed: boolean
  status: AppConnectionStatus
  owner: string
  lastSyncAt: string | null
  permissions: AppPermission[]
  errors: IntegrationErrorEntry[]
}

export interface PermissionAreaGroup {
  readonly area: PermissionArea
  readonly label: string
  readonly permissions: AppPermission[]
  readonly missingCount: number
  readonly sensitiveCount: number
}

export interface LocalActionLogEntry {
  readonly id: string
  readonly at: string
  readonly appName: string
  readonly message: string
  readonly tone: 'info' | 'success' | 'warning'
}

export interface AppsCatalogPrototypeProps {
  initialTab?: AppsTab
  isAdmin?: boolean
  companyName?: string
  roleName?: string
  demoApps?: readonly DemoAppRecord[]
}

export const APP_CATEGORY_LABELS: Readonly<Record<AppCategory, string>> = {
  accounting: 'Бухгалтерия',
  communications: 'Коммуникации',
  analytics: 'Аналитика',
  logistics: 'Логистика',
  documents: 'Документы',
}

export const PERMISSION_AREA_LABELS: Readonly<Record<PermissionArea, string>> = {
  crm: 'CRM и сделки',
  messenger: 'Коммуникации',
  finance: 'Финансы',
  documents: 'Документы',
  analytics: 'Аналитика',
  storage: 'Файлы',
  audit: 'Аудит',
}

export const APP_STATUS_LABELS: Readonly<Record<AppConnectionStatus, string>> = {
  available: 'Не подключено',
  active: 'Активно',
  missing_permission: 'Нет разрешения',
  expired_access: 'Истёк доступ',
  disconnected: 'Отключено',
}

export const APP_STATUS_TAG_TYPES: Readonly<
  Record<AppConnectionStatus, 'default' | 'success' | 'warning' | 'error' | 'info'>
> = {
  available: 'default',
  active: 'success',
  missing_permission: 'warning',
  expired_access: 'error',
  disconnected: 'default',
}

export const ADMIN_ROLE_CODES: ReadonlySet<string> = new Set([
  'admin',
  'account_admin',
  'company_admin',
  'owner',
  'superadmin',
])

export function groupPermissionsByArea(
  permissions: readonly AppPermission[],
): PermissionAreaGroup[] {
  const byArea = new Map<PermissionArea, AppPermission[]>()
  for (const perm of permissions) {
    const existing = byArea.get(perm.area)
    if (existing) {
      existing.push(perm)
    } else {
      byArea.set(perm.area, [perm])
    }
  }
  const result: PermissionAreaGroup[] = []
  for (const [area, items] of byArea.entries()) {
    result.push({
      area,
      label: PERMISSION_AREA_LABELS[area],
      permissions: items,
      missingCount: items.filter((p) => p.required && !p.granted).length,
      sensitiveCount: items.filter((p) => p.riskLevel === 'sensitive').length,
    })
  }
  return result
}

export function maskSecretValue(mask: string | null): string {
  if (!mask) return 'Не задан (секреты не сохраняются в макете)'
  if (mask.includes('••••')) return mask
  const tail = mask.length > 4 ? mask.slice(-4) : ''
  return `••••••••••••${tail}`
}

export function cloneDemoApp(app: DemoAppRecord): DemoAppRecord {
  return {
    ...app,
    dependentModules: [...app.dependentModules],
    fieldMappings: app.fieldMappings.map((m) => ({ ...m })),
    permissions: app.permissions.map((p) => ({ ...p })),
    errors: app.errors.map((e) => ({ ...e })),
  }
}

export function createDemoApps(): DemoAppRecord[] {
  const base: readonly DemoAppRecord[] = [
    {
      id: 'app-1c-sync',
      name: '1С:Бухгалтерия (Синхронизация)',
      vendor: 'Демо-коннектор',
      version: '2.4.1',
      category: 'accounting',
      icon: 'briefcase',
      description: 'Двусторонний обмен счетами, контрагентами и актами между CRM и учётной системой.',
      purpose: 'Автоматическая передача закрывающих документов и статусов оплат без ручного импорта.',
      dependentModules: ['Сделки', 'Счета и акты', 'Финансовый контроль'],
      disconnectImpact:
        'Перестанут обновляться статусы оплат в сделках и выгрузка счетов в учётную систему. Исторические документы останутся в CRM.',
      secretLabel: 'API-ключ обмена',
      secretMask: 'sk_demo_••••••••••••9a4c',
      secretUpdatedAt: '2026-11-15',
      installed: true,
      status: 'active',
      owner: 'Ольга Смирнова',
      lastSyncAt: '2026-12-22 14:20',
      permissions: [
        {
          code: 'crm.deals:read',
          area: 'crm',
          label: 'Чтение сделок и сумм',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: true,
          granted: true,
        },
        {
          code: 'crm.clients:read',
          area: 'crm',
          label: 'Чтение карточек контрагентов',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: true,
          granted: true,
        },
        {
          code: 'finance.invoices:write',
          area: 'finance',
          label: 'Обновление статусов счетов и оплат',
          accessLevel: 'write',
          riskLevel: 'sensitive',
          required: true,
          granted: true,
        },
        {
          code: 'audit.events:read',
          area: 'audit',
          label: 'Чтение отметок синхронизации в журнале',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: false,
          granted: true,
        },
      ],
      fieldMappings: [
        {
          id: 'm-1c-1',
          externalField: 'Контрагент.ИНН',
          internalField: 'company.inn',
          direction: 'bidirectional',
          status: 'ok',
        },
        {
          id: 'm-1c-2',
          externalField: 'Счёт.Номер',
          internalField: 'invoice.number',
          direction: 'outbound',
          status: 'ok',
        },
        {
          id: 'm-1c-3',
          externalField: 'Оплата.Статус',
          internalField: 'deal.payment_status',
          direction: 'inbound',
          status: 'ok',
        },
      ],
      errors: [],
    },
    {
      id: 'app-telephony',
      name: 'Облачная телефония АТС',
      vendor: 'Телеком-демо',
      version: '1.9.0',
      category: 'communications',
      icon: 'phone',
      description: 'Фиксация входящих и исходящих звонков в карточке клиента и журнале сделок.',
      purpose: 'Связывать звонки с клиентами и передавать статусы линии в мессенджер и воронку продаж.',
      dependentModules: ['Мессенджер', 'Карточка клиента', 'Воронка продаж'],
      disconnectImpact:
        'Новые звонки перестанут попадать в ленту клиента и создавать пропущенные задачи. Записи прошлых звонков сохранятся.',
      secretLabel: 'Токен доступа вебхуков',
      secretMask: 'tok_demo_••••••••••••3f1e',
      secretUpdatedAt: '2026-06-01',
      installed: true,
      status: 'expired_access',
      owner: 'Дмитрий Волков',
      lastSyncAt: '2026-12-18 09:05',
      permissions: [
        {
          code: 'crm.clients:read',
          area: 'crm',
          label: 'Поиск клиента по номеру телефона',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: true,
          granted: true,
        },
        {
          code: 'messenger.calls:write',
          area: 'messenger',
          label: 'Публикация событий звонков в переписку',
          accessLevel: 'write',
          riskLevel: 'sensitive',
          required: true,
          granted: true,
        },
        {
          code: 'crm.deals:read',
          area: 'crm',
          label: 'Привязка звонка к активной сделке',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: false,
          granted: true,
        },
      ],
      fieldMappings: [
        {
          id: 'm-tel-1',
          externalField: 'caller_e164',
          internalField: 'contact.phone',
          direction: 'inbound',
          status: 'ok',
        },
        {
          id: 'm-tel-2',
          externalField: 'agent_ext',
          internalField: 'user.extension',
          direction: 'inbound',
          status: 'warning',
          note: 'Обновление не выполнялось после истечения токена',
        },
        {
          id: 'm-tel-3',
          externalField: 'disposition',
          internalField: 'call.outcome',
          direction: 'inbound',
          status: 'blocked',
          note: 'Ожидается повторное подключение доступа',
        },
      ],
      errors: [
        {
          id: 'err-tel-1',
          code: 'TOKEN_EXPIRED_401',
          occurredAt: '2026-12-18 09:12',
          message: 'Срок действия токена истёк — требуется повторное подключение интеграции.',
          severity: 'error',
          resolved: false,
        },
      ],
    },
    {
      id: 'app-mail-gateway',
      name: 'Корпоративный почтовый шлюз',
      vendor: 'Почта-демо',
      version: '3.1.2',
      category: 'communications',
      icon: 'messages',
      description: 'Приём обращений клиентов и отправка системных уведомлений через доменную почту.',
      purpose: 'Сводить письма в единую очередь обращений и отправлять ответы прямо из карточки.',
      dependentModules: ['Входящие заявки', 'Уведомления', 'Сделки'],
      disconnectImpact:
        'Прекратится импорт писем во входящие заявки и отправка ответов клиентам из интерфейса CRM.',
      secretLabel: 'Пароль SMTP-шлюза',
      secretMask: 'smtp_demo_••••••••••••7b2d',
      secretUpdatedAt: '2026-10-20',
      installed: true,
      status: 'missing_permission',
      owner: 'Анна Кузнецова',
      lastSyncAt: '2026-12-21 18:42',
      permissions: [
        {
          code: 'messenger.mail:read',
          area: 'messenger',
          label: 'Чтение входящих писем и вложений',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: true,
          granted: true,
        },
        {
          code: 'messenger.mail:send',
          area: 'messenger',
          label: 'Отправка писем от имени домена',
          accessLevel: 'write',
          riskLevel: 'sensitive',
          required: true,
          granted: false,
        },
        {
          code: 'crm.clients:read',
          area: 'crm',
          label: 'Сопоставление отправителя с клиентом',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: true,
          granted: true,
        },
      ],
      fieldMappings: [
        {
          id: 'm-mail-1',
          externalField: 'From',
          internalField: 'inquiry.sender_email',
          direction: 'inbound',
          status: 'ok',
        },
        {
          id: 'm-mail-2',
          externalField: 'Subject',
          internalField: 'inquiry.title',
          direction: 'inbound',
          status: 'ok',
        },
        {
          id: 'm-mail-3',
          externalField: 'Reply-To',
          internalField: 'message.reply_address',
          direction: 'outbound',
          status: 'blocked',
          note: 'Заблокировано: не выдано право messenger.mail:send',
        },
      ],
      errors: [
        {
          id: 'err-mail-1',
          code: 'SCOPE_MISSING_403',
          occurredAt: '2026-12-21 18:44',
          message: 'Отсутствует обязательное разрешение messenger.mail:send для отправки ответов.',
          severity: 'warning',
          resolved: false,
        },
      ],
    },
    {
      id: 'app-bi-export',
      name: 'Коннектор BI-витрины',
      vendor: 'Аналитика-демо',
      version: '1.3.0',
      category: 'analytics',
      icon: 'bar-chart-3',
      description: 'Плановая выгрузка обезличенных агрегатов воронки и продаж для внешних дашбордов.',
      purpose: 'Формировать витрины данных для управленческой отчётности по расписанию.',
      dependentModules: ['Дашборды', 'Наборы данных'],
      disconnectImpact:
        'Внешние дашборды перестанут получать свежие срезы показателей; текущие наборы данных останутся в архиве.',
      secretLabel: 'Ключ чтения витрины',
      secretMask: 'bi_demo_••••••••••••0c88',
      secretUpdatedAt: '2026-09-12',
      installed: true,
      status: 'disconnected',
      owner: 'Сергей Морозов',
      lastSyncAt: '2026-12-10 22:00',
      permissions: [
        {
          code: 'bi.datasets:read',
          area: 'analytics',
          label: 'Чтение агрегированных наборов данных',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: true,
          granted: true,
        },
        {
          code: 'crm.deals:read',
          area: 'crm',
          label: 'Чтение этапов и дат сделок',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: true,
          granted: true,
        },
      ],
      fieldMappings: [
        {
          id: 'm-bi-1',
          externalField: 'stage_key',
          internalField: 'deal.stage_id',
          direction: 'outbound',
          status: 'warning',
          note: 'Выгрузка приостановлена администратором',
        },
        {
          id: 'm-bi-2',
          externalField: 'amount_minor',
          internalField: 'deal.amount_minor',
          direction: 'outbound',
          status: 'warning',
        },
      ],
      errors: [
        {
          id: 'err-bi-1',
          code: 'DISABLED_BY_ADMIN',
          occurredAt: '2026-12-11 08:30',
          message: 'Интеграция отключена администратором в рамках ревизии доступов.',
          severity: 'warning',
          resolved: true,
        },
      ],
    },
    {
      id: 'app-courier-api',
      name: 'Служба доставки Экспресс',
      vendor: 'Логистика-демо',
      version: '2.0.0',
      category: 'logistics',
      icon: 'package',
      description: 'Расчёт стоимости доставки, создание накладных и отслеживание статусов посылок.',
      purpose: 'Автоматизировать передачу заказов в доставку и уведомлять клиента о статусе отправления.',
      dependentModules: ['Заказы магазина', 'Склад'],
      disconnectImpact:
        'Автоматическая передача заказов перевозчику остановится; трек-номера придётся вносить вручную.',
      secretLabel: null,
      secretMask: null,
      secretUpdatedAt: null,
      installed: false,
      status: 'available',
      owner: '—',
      lastSyncAt: null,
      permissions: [
        {
          code: 'crm.orders:read',
          area: 'crm',
          label: 'Чтение состава и адреса заказа',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: true,
          granted: false,
        },
        {
          code: 'crm.orders:write',
          area: 'crm',
          label: 'Обновление трек-номера и статуса доставки',
          accessLevel: 'write',
          riskLevel: 'sensitive',
          required: true,
          granted: false,
        },
        {
          code: 'storage.labels:write',
          area: 'storage',
          label: 'Сохранение PDF-этикеток в файлы заказа',
          accessLevel: 'write',
          riskLevel: 'standard',
          required: false,
          granted: false,
        },
      ],
      fieldMappings: [
        {
          id: 'm-cou-1',
          externalField: 'recipient_address',
          internalField: 'order.delivery_address',
          direction: 'outbound',
          status: 'ok',
        },
        {
          id: 'm-cou-2',
          externalField: 'tracking_code',
          internalField: 'order.tracking_number',
          direction: 'inbound',
          status: 'ok',
        },
      ],
      errors: [],
    },
    {
      id: 'app-edo-docs',
      name: 'ЭДО Провайдер (Демо)',
      vendor: 'Подпись-демо',
      version: '1.5.4',
      category: 'documents',
      icon: 'file',
      description: 'Отправка договоров и закрывающих документов контрагентам через оператора ЭДО.',
      purpose: 'Ускорить подписание договоров и хранить статусы конвертов рядом со сделками.',
      dependentModules: ['Подписание', 'Сейф документов'],
      disconnectImpact:
        'Нельзя будет отправлять новые пакеты в ЭДО и получать статусы подписания. Ранее подписанные файлы останутся в сейфе.',
      secretLabel: null,
      secretMask: null,
      secretUpdatedAt: null,
      installed: false,
      status: 'available',
      owner: '—',
      lastSyncAt: null,
      permissions: [
        {
          code: 'documents.envelopes:read',
          area: 'documents',
          label: 'Просмотр статусов пакетов и подписей',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: true,
          granted: false,
        },
        {
          code: 'documents.envelopes:write',
          area: 'documents',
          label: 'Создание и отправка пакетов документов',
          accessLevel: 'write',
          riskLevel: 'sensitive',
          required: true,
          granted: false,
        },
        {
          code: 'crm.clients:read',
          area: 'crm',
          label: 'Чтение реквизитов контрагента',
          accessLevel: 'read',
          riskLevel: 'standard',
          required: true,
          granted: false,
        },
      ],
      fieldMappings: [
        {
          id: 'm-edo-1',
          externalField: 'package_id',
          internalField: 'envelope.external_ref',
          direction: 'bidirectional',
          status: 'ok',
        },
        {
          id: 'm-edo-2',
          externalField: 'signer_status',
          internalField: 'envelope.state',
          direction: 'inbound',
          status: 'ok',
        },
      ],
      errors: [],
    },
  ]
  return base.map(cloneDemoApp)
}
</script>

<script setup lang="ts">
import { type Pinia } from 'pinia'
import { computed, getCurrentInstance, ref, watch } from 'vue'
import {
  FxCard,
  FxCheckbox,
  FxModal,
  FxSelect,
  FxTag,
} from '~/components/ui/controls'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxEmptyState from '~/components/ui/FxEmptyState.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import FxPageHeader from '~/components/ui/FxPageHeader.vue'
import FxSearchInput from '~/components/ui/FxSearchInput.vue'
import { useShellStore } from '~/stores/shell.store'

const props = withDefaults(defineProps<AppsCatalogPrototypeProps>(), {
  initialTab: 'catalog',
  isAdmin: undefined,
  companyName: undefined,
  roleName: undefined,
  demoApps: undefined,
})

interface SessionContextSnapshot {
  isAdmin: boolean
  companyName: string | null
  roleName: string | null
}

const currentPinia = (getCurrentInstance()?.appContext.config.globalProperties.$pinia as Pinia | undefined) ?? null

function readSessionContextSafely(): SessionContextSnapshot {
  if (!currentPinia) {
    return { isAdmin: false, companyName: null, roleName: null }
  }
  try {
    const shell = useShellStore(currentPinia)
    const ctx = shell.bootstrap?.context
    if (!ctx) {
      return { isAdmin: false, companyName: null, roleName: null }
    }
    const activeRole = ctx.switchable_roles.find((r) => r.role_id === ctx.active_role_id)
    const isAdminRole = activeRole
      ? ADMIN_ROLE_CODES.has(activeRole.code.trim().toLowerCase())
      : false
    return {
      isAdmin: isAdminRole,
      companyName: ctx.company_name || null,
      roleName: ctx.active_role_name || activeRole?.name || null,
    }
  } catch {
    return { isAdmin: false, companyName: null, roleName: null }
  }
}

const sessionSnapshot = computed(() => readSessionContextSafely())

// Fail-closed: unless explicitly granted via prop or confirmed admin role in active Pinia bootstrap, deny mutations.
const effectiveIsAdmin = computed<boolean>(() =>
  props.isAdmin !== undefined ? props.isAdmin : sessionSnapshot.value.isAdmin,
)

const displayCompanyName = computed<string>(
  () => props.companyName ?? sessionSnapshot.value.companyName ?? 'Демо-компания',
)

const displayRoleName = computed<string>(() => {
  if (props.roleName) return props.roleName
  if (sessionSnapshot.value.roleName) return sessionSnapshot.value.roleName
  return effectiveIsAdmin.value ? 'Администратор' : 'Сотрудник (просмотр)'
})

function buildInitialApps(): DemoAppRecord[] {
  return props.demoApps ? props.demoApps.map(cloneDemoApp) : createDemoApps()
}

const activeTab = ref<AppsTab>(props.initialTab)
watch(
  () => props.initialTab,
  (next) => {
    activeTab.value = next
  },
)

const apps = ref<DemoAppRecord[]>(buildInitialApps())
const searchQuery = ref('')
const categoryFilter = ref<AppCategory | 'all'>('all')
const areaFilter = ref<PermissionArea | 'all'>('all')
const statusFilter = ref<AppConnectionStatus | 'all'>('all')
const catalogStateFilter = ref<'all' | 'available' | 'connected'>('all')

const selectedAppId = ref<string>(resolveDefaultSelectedId(props.initialTab, apps.value))
const disconnectTargetId = ref<string | null>(null)
const statusFeedback = ref<{ tone: 'info' | 'success' | 'warning'; text: string } | null>(null)
const accessDeniedNotice = ref<string | null>(null)
const actionSeq = ref(1)
const actionLog = ref<LocalActionLogEntry[]>([])

function resolveDefaultSelectedId(tab: AppsTab, list: readonly DemoAppRecord[]): string {
  if (tab === 'integrations') {
    return (
      list.find((a) => a.installed && (a.errors.some((e) => !e.resolved) || a.status !== 'active'))
        ?.id ??
      list.find((a) => a.installed)?.id ??
      list[0]?.id ??
      ''
    )
  }
  if (tab === 'connected') {
    return list.find((a) => a.installed)?.id ?? list[0]?.id ?? ''
  }
  return list[0]?.id ?? ''
}

const TABS: readonly { id: AppsTab; label: string; routeHint: string; icon: string }[] = [
  { id: 'catalog', label: 'Каталог приложений', routeHint: '/apps/catalog', icon: 'package' },
  { id: 'connected', label: 'Подключённые', routeHint: '/apps/connected', icon: 'plug' },
  { id: 'integrations', label: 'Интеграции и диагностика', routeHint: '/admin/integrations', icon: 'settings' },
]

const categoryOptions = computed(() => [
  { label: 'Все категории', value: 'all' },
  ...Object.entries(APP_CATEGORY_LABELS).map(([value, label]) => ({ label, value })),
])

const areaOptions = computed(() => [
  { label: 'Все области прав', value: 'all' },
  ...Object.entries(PERMISSION_AREA_LABELS).map(([value, label]) => ({ label, value })),
])

const statusOptions = [
  { label: 'Любое состояние', value: 'all' },
  { label: 'Активно', value: 'active' },
  { label: 'Нет разрешения', value: 'missing_permission' },
  { label: 'Истёк доступ', value: 'expired_access' },
  { label: 'Отключено', value: 'disconnected' },
]

const catalogStateOptions = [
  { label: 'Все приложения', value: 'all' },
  { label: 'Доступно к подключению', value: 'available' },
  { label: 'Уже добавлено', value: 'connected' },
]

const connectedApps = computed(() => apps.value.filter((a) => a.installed))
const attentionCount = computed(
  () =>
    apps.value.filter(
      (a) => a.installed && (a.status === 'missing_permission' || a.status === 'expired_access'),
    ).length,
)

function matchesCommonFilters(app: DemoAppRecord): boolean {
  if (categoryFilter.value !== 'all' && app.category !== categoryFilter.value) {
    return false
  }
  if (
    areaFilter.value !== 'all' &&
    !app.permissions.some((p) => p.area === areaFilter.value)
  ) {
    return false
  }
  const q = searchQuery.value.trim().toLowerCase()
  if (q) {
    const haystack = [
      app.name,
      app.vendor,
      app.description,
      app.purpose,
      app.owner,
      APP_CATEGORY_LABELS[app.category],
      APP_STATUS_LABELS[app.status],
      ...app.permissions.flatMap((p) => [p.code, p.label, PERMISSION_AREA_LABELS[p.area]]),
      ...app.dependentModules,
    ]
      .join(' ')
      .toLowerCase()
    if (!haystack.includes(q)) return false
  }
  return true
}

const filteredApps = computed(() => {
  return apps.value.filter((app) => {
    if (!matchesCommonFilters(app)) return false
    if (activeTab.value === 'catalog') {
      if (catalogStateFilter.value === 'available' && app.installed) return false
      if (catalogStateFilter.value === 'connected' && !app.installed) return false
      return true
    }
    if (!app.installed) return false
    if (statusFilter.value !== 'all' && app.status !== statusFilter.value) return false
    return true
  })
})

const selectedApp = computed<DemoAppRecord | null>(() => {
  const inFiltered = filteredApps.value.find((a) => a.id === selectedAppId.value)
  if (inFiltered) return inFiltered
  if (activeTab.value === 'catalog') {
    return filteredApps.value[0] ?? null
  }
  return filteredApps.value[0] ?? null
})

const selectedPermissionGroups = computed<PermissionAreaGroup[]>(() =>
  selectedApp.value ? groupPermissionsByArea(selectedApp.value.permissions) : [],
)

const disconnectTarget = computed<DemoAppRecord | null>(() =>
  disconnectTargetId.value
    ? apps.value.find((a) => a.id === disconnectTargetId.value) ?? null
    : null,
)

const hasActiveFilters = computed(
  () =>
    searchQuery.value.trim().length > 0 ||
    categoryFilter.value !== 'all' ||
    areaFilter.value !== 'all' ||
    statusFilter.value !== 'all' ||
    catalogStateFilter.value !== 'all',
)

const activeHeaderMeta = computed(() => {
  if (activeTab.value === 'connected') {
    return {
      title: 'Подключённые приложения',
      description: 'Владельцы, состояние обмена, выданные разрешения и безопасное отключение в макете.',
    }
  }
  if (activeTab.value === 'integrations') {
    return {
      title: 'Интеграции и диагностика',
      description: 'Сопоставление полей, скрытые секреты, разбор ошибок и влияние отключения на процессы.',
    }
  }
  return {
    title: 'Каталог приложений',
    description: 'Поиск расширений, назначение и границы требуемых разрешений по областям.',
  }
})

function switchTab(tab: AppsTab): void {
  activeTab.value = tab
  accessDeniedNotice.value = null
  const list = tab === 'catalog' ? apps.value : connectedApps.value
  if (!list.some((a) => a.id === selectedAppId.value)) {
    selectedAppId.value = resolveDefaultSelectedId(tab, apps.value)
  }
}

function resetFilters(): void {
  searchQuery.value = ''
  categoryFilter.value = 'all'
  areaFilter.value = 'all'
  statusFilter.value = 'all'
  catalogStateFilter.value = 'all'
}

function selectApp(appId: string): void {
  selectedAppId.value = appId
  accessDeniedNotice.value = null
}

function pushLog(appName: string, message: string, tone: LocalActionLogEntry['tone']): void {
  const id = `log-${actionSeq.value++}`
  actionLog.value = [
    { id, at: 'только что (локально)', appName, message, tone },
    ...actionLog.value.slice(0, 7),
  ]
  statusFeedback.value = { tone, text: `${appName}: ${message}` }
}

function guardAdmin(actionLabel: string): boolean {
  if (effectiveIsAdmin.value) {
    accessDeniedNotice.value = null
    return true
  }
  accessDeniedNotice.value = `Недостаточно прав: действие «${actionLabel}» доступно только администратору компании. Роль «${displayRoleName.value}» работает в режиме просмотра.`
  return false
}

function missingRequiredPermissions(app: DemoAppRecord): AppPermission[] {
  return app.permissions.filter((p) => p.required && !p.granted)
}

function unresolvedErrorsCount(app: DemoAppRecord): number {
  return app.errors.filter((e) => !e.resolved).length
}

function directionLabel(direction: IntegrationFieldMapping['direction']): string {
  if (direction === 'inbound') return 'В CRM'
  if (direction === 'outbound') return 'Из CRM'
  return 'Двусторонний'
}

function mappingStatusLabel(status: IntegrationFieldMapping['status']): string {
  if (status === 'ok') return 'Сопоставлено'
  if (status === 'warning') return 'Пауза / проверка'
  return 'Заблокировано'
}

function mappingTagType(status: IntegrationFieldMapping['status']): 'success' | 'warning' | 'error' {
  if (status === 'ok') return 'success'
  if (status === 'warning') return 'warning'
  return 'error'
}

function connectApp(appId: string): void {
  const app = apps.value.find((a) => a.id === appId)
  if (!app) return
  if (!guardAdmin(`подключение «${app.name}»`)) return
  app.installed = true
  app.status = 'active'
  app.owner = `${displayRoleName.value} (локально)`
  app.lastSyncAt = 'только что (макет)'
  for (const perm of app.permissions) {
    if (perm.required) perm.granted = true
  }
  selectedAppId.value = app.id
  pushLog(
    app.name,
    'подключено локально в макете с обязательными разрешениями (внешний запрос не выполнялся)',
    'success',
  )
}

function togglePermission(appId: string, permissionCode: string): void {
  const app = apps.value.find((a) => a.id === appId)
  if (!app) return
  if (!guardAdmin(`изменение разрешения ${permissionCode}`)) return
  const perm = app.permissions.find((p) => p.code === permissionCode)
  if (!perm) return
  perm.granted = !perm.granted
  if (app.installed && app.status !== 'disconnected' && app.status !== 'expired_access') {
    const missing = missingRequiredPermissions(app)
    app.status = missing.length > 0 ? 'missing_permission' : 'active'
    if (missing.length === 0) {
      for (const err of app.errors) {
        if (err.code === 'SCOPE_MISSING_403') err.resolved = true
      }
    }
  }
  pushLog(
    app.name,
    perm.granted
      ? `локально выдано разрешение ${perm.code}`
      : `локально отозвано разрешение ${perm.code}`,
    perm.granted ? 'success' : 'warning',
  )
}

function grantMissingPermissions(appId: string): void {
  const app = apps.value.find((a) => a.id === appId)
  if (!app) return
  if (!guardAdmin(`выдача недостающих прав для «${app.name}»`)) return
  const missing = missingRequiredPermissions(app)
  if (missing.length === 0) return
  for (const perm of missing) {
    perm.granted = true
  }
  for (const err of app.errors) {
    if (err.code === 'SCOPE_MISSING_403') err.resolved = true
  }
  if (app.status === 'missing_permission') {
    app.status = 'active'
    app.lastSyncAt = 'только что (макет)'
  }
  pushLog(
    app.name,
    `локально выданы недостающие права: ${missing.map((p) => p.code).join(', ')}`,
    'success',
  )
}

function reconnectApp(appId: string): void {
  const app = apps.value.find((a) => a.id === appId)
  if (!app) return
  if (!guardAdmin(`повторное подключение «${app.name}»`)) return
  app.installed = true
  const missing = missingRequiredPermissions(app)
  app.status = missing.length > 0 ? 'missing_permission' : 'active'
  app.lastSyncAt = 'только что (макет)'
  for (const err of app.errors) {
    if (err.code === 'TOKEN_EXPIRED_401' || err.code === 'DISABLED_BY_ADMIN') {
      err.resolved = true
    }
  }
  pushLog(
    app.name,
    'повторное подключение выполнено локально в макете (секрет не раскрыт, запрос не отправлен)',
    'success',
  )
}

function requestDisconnect(appId: string): void {
  const app = apps.value.find((a) => a.id === appId)
  if (!app || !app.installed) return
  if (!guardAdmin(`отключение «${app.name}»`)) return
  disconnectTargetId.value = app.id
}

function cancelDisconnect(): void {
  const target = disconnectTarget.value
  disconnectTargetId.value = null
  if (target) {
    pushLog(target.name, 'отключение отменено — интеграция сохранила текущее состояние', 'info')
  }
}

function confirmDisconnect(): void {
  const target = disconnectTarget.value
  if (!target) return
  if (!guardAdmin(`подтверждение отключения «${target.name}»`)) {
    disconnectTargetId.value = null
    return
  }
  target.status = 'disconnected'
  disconnectTargetId.value = null
  pushLog(
    target.name,
    'локально отключено в макете; зависимые разделы помечены как ожидающие обмена',
    'warning',
  )
}

function resetDemoState(): void {
  apps.value = buildInitialApps()
  resetFilters()
  disconnectTargetId.value = null
  accessDeniedNotice.value = null
  statusFeedback.value = null
  actionLog.value = []
  selectedAppId.value = resolveDefaultSelectedId(activeTab.value, apps.value)
}

defineExpose({
  effectiveIsAdmin,
  activeTab,
  connectApp,
  togglePermission,
  grantMissingPermissions,
  reconnectApp,
  requestDisconnect,
  confirmDisconnect,
  cancelDisconnect,
})
</script>

<template>
  <section class="fx-work fx-apps-proto" data-testid="apps-catalog-prototype">
    <FxAlert
      type="info"
      :title="APPS_PROTOTYPE_MARKER_LABEL"
      class="fx-apps-proto__banner"
      role="status"
      data-testid="apps-prototype-banner"
    >
      Все сценарии выполняются локально в памяти страницы ({{ displayCompanyName }} ·
      {{ displayRoleName }}). Секреты скрыты, внешние API-запросы и реальные подключения отключены.
    </FxAlert>

    <FxPageHeader
      :title="activeHeaderMeta.title"
      :description="activeHeaderMeta.description"
      eyebrow="Макет · Приложения и интеграции"
    >
      <template #actions>
        <FxTag
          size="small"
          :type="effectiveIsAdmin ? 'success' : 'warning'"
          data-testid="apps-role-badge"
        >
          {{ effectiveIsAdmin ? 'Администратор: права доступны' : 'Только просмотр (не-админ)' }}
        </FxTag>
        <FxButton
          size="small"
          type="default"
          data-testid="apps-reset-demo-btn"
          @click="resetDemoState"
        >
          Сбросить демо
        </FxButton>
      </template>
      <template #search>
        <FxSearchInput
          v-model="searchQuery"
          placeholder="Поиск по приложению, владельцу или праву"
          aria-label="Поиск по приложениям и интеграциям"
          data-testid="apps-search-input"
        />
      </template>
    </FxPageHeader>

    <FxAlert
      v-if="!effectiveIsAdmin"
      type="warning"
      title="Ограничение доступа: выдача прав запрещена"
      class="fx-apps-proto__notice"
      data-testid="apps-non-admin-notice"
    >
      Текущая роль «{{ displayRoleName }}» не является администратором. Вы можете просматривать
      каталог, границы разрешений и диагностику, но подключение, выдача/отзыв прав, повторное
      подключение и отключение заблокированы.
    </FxAlert>

    <FxAlert
      v-if="accessDeniedNotice"
      type="error"
      title="Действие отклонено"
      class="fx-apps-proto__notice"
      role="alert"
      data-testid="apps-access-denied-notice"
    >
      {{ accessDeniedNotice }}
    </FxAlert>

    <FxAlert
      v-if="statusFeedback"
      :type="statusFeedback.tone"
      class="fx-apps-proto__notice"
      role="status"
      data-testid="apps-status-feedback"
    >
      {{ statusFeedback.text }}
    </FxAlert>

    <div class="fx-apps-proto__tabs" role="tablist" aria-label="Разделы приложений и интеграций">
      <button
        v-for="tab in TABS"
        :key="tab.id"
        type="button"
        role="tab"
        class="fx-apps-proto__tab"
        :class="{ 'is-active': activeTab === tab.id }"
        :aria-selected="activeTab === tab.id"
        :data-testid="`apps-tab-${tab.id}`"
        @click="switchTab(tab.id)"
      >
        <FxIcon :name="tab.icon" :size="16" />
        <span>{{ tab.label }}</span>
        <span
          v-if="tab.id === 'connected'"
          class="fx-apps-proto__tab-count"
        >
          {{ connectedApps.length }}
        </span>
        <span
          v-if="tab.id === 'integrations' && attentionCount > 0"
          class="fx-apps-proto__tab-count is-alert"
          :aria-label="`Требуют внимания: ${attentionCount}`"
        >
          {{ attentionCount }}
        </span>
      </button>
    </div>

    <div class="fx-apps-proto__filters" aria-label="Фильтры списка приложений">
      <div class="fx-apps-proto__filter">
        <label class="fx-apps-proto__filter-label">Категория</label>
        <FxSelect
          v-model:value="categoryFilter"
          :options="categoryOptions"
          size="small"
          aria-label="Фильтр по категории"
          data-testid="apps-filter-category"
        />
      </div>

      <div class="fx-apps-proto__filter">
        <label class="fx-apps-proto__filter-label">Область прав</label>
        <FxSelect
          v-model:value="areaFilter"
          :options="areaOptions"
          size="small"
          aria-label="Фильтр по области прав"
          data-testid="apps-filter-area"
        />
      </div>

      <div v-if="activeTab === 'catalog'" class="fx-apps-proto__filter">
        <label class="fx-apps-proto__filter-label">Статус в компании</label>
        <FxSelect
          v-model:value="catalogStateFilter"
          :options="catalogStateOptions"
          size="small"
          aria-label="Фильтр по статусу установки"
          data-testid="apps-filter-catalog-state"
        />
      </div>

      <div v-else class="fx-apps-proto__filter">
        <label class="fx-apps-proto__filter-label">Состояние</label>
        <FxSelect
          v-model:value="statusFilter"
          :options="statusOptions"
          size="small"
          aria-label="Фильтр по состоянию интеграции"
          data-testid="apps-filter-status"
        />
      </div>

      <FxButton
        v-if="hasActiveFilters"
        size="small"
        quaternary
        data-testid="apps-reset-filters-btn"
        @click="resetFilters"
      >
        Сбросить фильтры
      </FxButton>
    </div>

    <div
      class="fx-apps-proto__workspace"
      role="tabpanel"
      :aria-label="activeHeaderMeta.title"
    >
      <div class="fx-apps-proto__list">
        <FxEmptyState
          v-if="filteredApps.length === 0"
          title="По текущим фильтрам ничего не найдено"
          description="Измените поисковый запрос или сбросьте фильтры категории, области прав и состояния."
          icon="search"
          data-testid="apps-empty-state"
        >
          <FxButton size="small" type="primary" @click="resetFilters">
            Показать все
          </FxButton>
        </FxEmptyState>

        <FxCard
          v-for="app in filteredApps"
          v-else
          :key="app.id"
          size="small"
          class="fx-apps-proto__card"
          :class="{ 'is-selected': selectedApp?.id === app.id }"
          :data-testid="`app-card-${app.id}`"
          @click="selectApp(app.id)"
        >
          <div class="fx-apps-proto__card-head">
            <div class="round fx-apps-proto__icon">
              <FxIcon :name="app.icon" :size="18" />
            </div>
            <div class="fx-apps-proto__card-title-wrap">
              <div class="fx-apps-proto__card-title-row">
                <h3>{{ app.name }}</h3>
                <FxTag
                  size="small"
                  :type="APP_STATUS_TAG_TYPES[app.status]"
                  :data-testid="`app-status-${app.id}`"
                >
                  {{ APP_STATUS_LABELS[app.status] }}
                </FxTag>
              </div>
              <p class="muted">
                {{ APP_CATEGORY_LABELS[app.category] }} · {{ app.vendor }} · v{{ app.version }}
              </p>
            </div>
          </div>

          <p class="fx-apps-proto__card-desc">{{ app.description }}</p>

          <dl class="fx-apps-proto__meta">
            <div>
              <dt>Владелец</dt>
              <dd>{{ app.owner }}</dd>
            </div>
            <div>
              <dt>Последний обмен</dt>
              <dd>{{ app.lastSyncAt ?? 'Ещё не выполнялся' }}</dd>
            </div>
            <div>
              <dt>Границы прав</dt>
              <dd>
                {{ app.permissions.length }} шт.
                <span
                  v-if="missingRequiredPermissions(app).length > 0"
                  class="fx-apps-proto__warn-inline"
                >
                  (не хватает: {{ missingRequiredPermissions(app).length }})
                </span>
              </dd>
            </div>
            <div v-if="activeTab === 'integrations'">
              <dt>Ошибки</dt>
              <dd>{{ unresolvedErrorsCount(app) }}</dd>
            </div>
          </dl>

          <div class="fx-apps-proto__areas-strip">
            <FxTag
              v-for="group in groupPermissionsByArea(app.permissions)"
              :key="group.area"
              size="small"
              :type="group.missingCount > 0 ? 'warning' : 'default'"
            >
              {{ group.label }}
            </FxTag>
          </div>

          <div class="fx-apps-proto__card-actions" @click.stop>
            <FxButton
              size="small"
              quaternary
              :data-testid="`inspect-app-${app.id}`"
              @click="selectApp(app.id)"
            >
              Права и детали
            </FxButton>

            <FxButton
              v-if="!app.installed"
              size="small"
              type="primary"
              :disabled="!effectiveIsAdmin"
              :title="!effectiveIsAdmin ? 'Только для администратора' : 'Добавить локально в макете'"
              :data-testid="`connect-app-${app.id}`"
              @click="connectApp(app.id)"
            >
              Подключить в макете
            </FxButton>

            <template v-else>
              <FxButton
                v-if="app.status === 'missing_permission'"
                size="small"
                type="warning"
                :disabled="!effectiveIsAdmin"
                :title="!effectiveIsAdmin ? 'Только для администратора' : 'Выдать недостающие права в макете'"
                :data-testid="`grant-missing-btn-${app.id}`"
                @click="grantMissingPermissions(app.id)"
              >
                Выдать права (макет)
              </FxButton>

              <FxButton
                v-if="app.status === 'expired_access' || app.status === 'disconnected'"
                size="small"
                type="primary"
                :disabled="!effectiveIsAdmin"
                :title="!effectiveIsAdmin ? 'Только для администратора' : 'Повторное подключение в макете'"
                :data-testid="`reconnect-app-${app.id}`"
                @click="reconnectApp(app.id)"
              >
                Переподключить (макет)
              </FxButton>

              <FxButton
                v-if="app.status !== 'disconnected'"
                size="small"
                type="error"
                quaternary
                :disabled="!effectiveIsAdmin"
                :title="!effectiveIsAdmin ? 'Только для администратора' : 'Показать последствия отключения'"
                :data-testid="`disconnect-app-${app.id}`"
                @click="requestDisconnect(app.id)"
              >
                Отключить
              </FxButton>
            </template>
          </div>
        </FxCard>
      </div>

      <aside
        v-if="selectedApp"
        class="surface pad fx-apps-proto__detail"
        aria-label="Детали приложения и границы доступа"
        data-testid="app-detail-panel"
      >
        <div class="fx-apps-proto__detail-head">
          <div class="round">
            <FxIcon :name="selectedApp.icon" :size="20" />
          </div>
          <div class="fx-apps-proto__detail-copy">
            <h2>{{ selectedApp.name }}</h2>
            <p class="muted">
              {{ APP_CATEGORY_LABELS[selectedApp.category] }} · владелец: {{ selectedApp.owner }}
            </p>
          </div>
          <FxTag size="small" :type="APP_STATUS_TAG_TYPES[selectedApp.status]">
            {{ APP_STATUS_LABELS[selectedApp.status] }}
          </FxTag>
        </div>

        <p class="fx-apps-proto__purpose">{{ selectedApp.purpose }}</p>

        <section class="fx-apps-proto__section" data-testid="app-secret-section">
          <h3>Секреты и подключение</h3>
          <div class="fx-apps-proto__secret-box">
            <div class="fx-apps-proto__secret-row">
              <FxIcon name="shield" :size="16" />
              <span class="fx-apps-proto__secret-label">
                {{ selectedApp.secretLabel ?? 'Учётные данные' }}:
              </span>
              <code class="fx-apps-proto__secret-mask" data-testid="app-secret-mask">
                {{ maskSecretValue(selectedApp.secretMask) }}
              </code>
            </div>
            <p class="muted">
              Секреты скрыты и не передаются в браузер.
              <span v-if="selectedApp.secretUpdatedAt">
                Обновлено: {{ selectedApp.secretUpdatedAt }}.
              </span>
              Последний обмен: {{ selectedApp.lastSyncAt ?? 'не выполнялся' }}.
            </p>
          </div>
        </section>

        <section class="fx-apps-proto__section" data-testid="app-permissions-section">
          <div class="fx-apps-proto__section-head">
            <h3>Границы доступа по областям</h3>
            <span class="muted">
              {{ effectiveIsAdmin ? 'Управление в макете' : 'Только просмотр' }}
            </span>
          </div>

          <div
            v-for="group in selectedPermissionGroups"
            :key="group.area"
            class="fx-apps-proto__perm-group"
            :data-testid="`perm-group-${group.area}`"
          >
            <div class="fx-apps-proto__perm-group-head">
              <strong>{{ group.label }}</strong>
              <span class="muted">{{ group.permissions.length }} прав</span>
            </div>

            <div
              v-for="perm in group.permissions"
              :key="perm.code"
              class="fx-apps-proto__perm-row"
              :data-testid="`perm-row-${perm.code}`"
            >
              <FxCheckbox
                :checked="perm.granted"
                :disabled="!effectiveIsAdmin"
                :aria-label="`Разрешение ${perm.label}`"
                :data-testid="`perm-toggle-${perm.code}`"
                @update:checked="togglePermission(selectedApp.id, perm.code)"
              />
              <div class="fx-apps-proto__perm-copy">
                <div class="fx-apps-proto__perm-title">
                  <span>{{ perm.label }}</span>
                  <FxTag size="small" :type="perm.accessLevel === 'write' ? 'info' : 'default'">
                    {{ perm.accessLevel === 'write' ? 'Запись' : 'Чтение' }}
                  </FxTag>
                  <FxTag v-if="perm.riskLevel === 'sensitive'" size="small" type="warning">
                    Чувствительное
                  </FxTag>
                  <FxTag v-if="perm.required && !perm.granted" size="small" type="error">
                    Не выдано
                  </FxTag>
                </div>
                <code class="fx-apps-proto__perm-code">{{ perm.code }}</code>
              </div>
            </div>
          </div>
        </section>

        <section
          v-if="activeTab === 'integrations' || selectedApp.installed"
          class="fx-apps-proto__section"
          data-testid="app-mapping-section"
        >
          <h3>Сопоставление полей</h3>
          <div class="fx-apps-proto__mapping-list">
            <div
              v-for="row in selectedApp.fieldMappings"
              :key="row.id"
              class="fx-apps-proto__mapping-row"
            >
              <div class="fx-apps-proto__mapping-fields">
                <code>{{ row.externalField }}</code>
                <span class="muted">→ {{ directionLabel(row.direction) }} →</span>
                <code>{{ row.internalField }}</code>
              </div>
              <FxTag size="small" :type="mappingTagType(row.status)">
                {{ mappingStatusLabel(row.status) }}
              </FxTag>
              <p v-if="row.note" class="muted fx-apps-proto__mapping-note">{{ row.note }}</p>
            </div>
          </div>
        </section>

        <section
          v-if="activeTab === 'integrations' || selectedApp.errors.length > 0"
          class="fx-apps-proto__section"
          data-testid="app-errors-section"
        >
          <h3>Диагностика и ошибки</h3>
          <p v-if="selectedApp.errors.length === 0" class="muted">
            Активных ошибок обмена в демо-наборе нет.
          </p>
          <div
            v-for="err in selectedApp.errors"
            :key="err.id"
            class="fx-apps-proto__error-row"
            :class="{ 'is-resolved': err.resolved }"
            :data-testid="`app-error-${err.code}`"
          >
            <div class="fx-apps-proto__error-head">
              <code>{{ err.code }}</code>
              <span class="muted">{{ err.occurredAt }}</span>
              <FxTag size="small" :type="err.resolved ? 'success' : err.severity">
                {{ err.resolved ? 'Устранено в макете' : 'Требует внимания' }}
              </FxTag>
            </div>
            <p>{{ err.message }}</p>
          </div>
        </section>

        <section class="fx-apps-proto__section" data-testid="app-impact-section">
          <h3>Зависимые разделы и влияние отключения</h3>
          <div class="fx-apps-proto__areas-strip">
            <FxTag
              v-for="mod in selectedApp.dependentModules"
              :key="mod"
              size="small"
              type="info"
            >
              {{ mod }}
            </FxTag>
          </div>
          <p class="muted">{{ selectedApp.disconnectImpact }}</p>
        </section>

        <section
          v-if="actionLog.length > 0"
          class="fx-apps-proto__section"
          data-testid="app-local-log"
        >
          <h3>Журнал действий макета</h3>
          <ul class="fx-apps-proto__log">
            <li v-for="entry in actionLog" :key="entry.id">
              <strong>{{ entry.appName }}</strong>: {{ entry.message }}
              <span class="muted">({{ entry.at }})</span>
            </li>
          </ul>
        </section>
      </aside>
    </div>

    <FxModal
      :show="disconnectTarget !== null"
      preset="card"
      title="Подтверждение отключения в макете"
      class="fx-apps-proto__modal"
      :closable="true"
      data-testid="disconnect-confirm-modal"
      @update:show="(val: boolean) => { if (!val) cancelDisconnect() }"
    >
      <div v-if="disconnectTarget" class="stack">
        <p>
          Отключить <strong>{{ disconnectTarget.name }}</strong>? Действие выполняется локально
          и не отправляет внешних запросов.
        </p>

        <div>
          <p class="muted">Зависимые разделы, которые перестанут получать обмен:</p>
          <ul class="fx-apps-proto__impact-list" data-testid="disconnect-impact-list">
            <li v-for="mod in disconnectTarget.dependentModules" :key="mod">
              {{ mod }}
            </li>
          </ul>
        </div>

        <FxAlert type="warning" data-testid="disconnect-impact-warning">
          {{ disconnectTarget.disconnectImpact }}
        </FxAlert>

        <div class="fx-apps-proto__modal-actions">
          <FxButton
            type="default"
            data-testid="disconnect-cancel-btn"
            @click="cancelDisconnect"
          >
            Отмена (оставить подключённым)
          </FxButton>
          <FxButton
            type="error"
            :disabled="!effectiveIsAdmin"
            data-testid="disconnect-confirm-btn"
            @click="confirmDisconnect"
          >
            Отключить в макете
          </FxButton>
        </div>
      </div>
    </FxModal>
  </section>
</template>

<style scoped lang="scss">
.fx-apps-proto {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  min-width: 0;

  &__banner,
  &__notice {
    border-radius: var(--radius-md);
  }

  &__tabs {
    display: flex;
    flex-wrap: wrap;
    gap: var(--spacing-2xs);
    border-bottom: 1px solid var(--color-border);
    padding-bottom: var(--spacing-2xs);
  }

  &__tab {
    display: inline-flex;
    align-items: center;
    gap: var(--spacing-2xs);
    padding: var(--spacing-xs) var(--spacing-sm);
    border: 1px solid transparent;
    border-radius: var(--radius-md);
    background: transparent;
    color: var(--color-text-muted);
    font: inherit;
    font-weight: 500;
    cursor: pointer;
    transition: background-color 0.15s ease, color 0.15s ease, border-color 0.15s ease;

    &:hover {
      background: var(--color-bg-subtle);
      color: var(--color-text);
    }

    &:focus-visible {
      outline: 2px solid var(--color-focus-ring);
      outline-offset: 2px;
    }

    &.is-active {
      background: var(--color-bg-elevated);
      border-color: var(--color-border-strong);
      color: var(--color-text);
      font-weight: 600;
    }
  }

  &__tab-count {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-width: 20px;
    height: 20px;
    padding: 0 6px;
    border-radius: 999px;
    background: var(--color-bg-subtle);
    color: var(--color-text-muted);
    font-size: 11px;
    font-weight: 600;

    &.is-alert {
      background: color-mix(in srgb, var(--color-action-primary) 16%, transparent);
      color: var(--color-action-primary);
    }
  }

  &__filters {
    display: flex;
    flex-wrap: wrap;
    align-items: flex-end;
    gap: var(--spacing-sm);
  }

  &__filter {
    display: flex;
    flex-direction: column;
    gap: 4px;
    min-width: 180px;
    flex: 0 1 220px;
  }

  &__filter-label {
    font-size: 12px;
    color: var(--color-text-muted);
  }

  &__workspace {
    display: grid;
    grid-template-columns: minmax(0, 1.15fr) minmax(320px, 0.85fr);
    gap: var(--spacing-md);
    align-items: start;
  }

  &__list {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-sm);
    min-width: 0;
  }

  &__card {
    cursor: pointer;
    border-color: var(--color-border);
    transition: border-color 0.15s ease, box-shadow 0.15s ease;

    &.is-selected {
      border-color: var(--color-action-primary);
      box-shadow: var(--shadow-sm);
    }
  }

  &__card-head {
    display: flex;
    align-items: flex-start;
    gap: var(--spacing-sm);
  }

  &__card-title-wrap {
    min-width: 0;
    flex: 1;
  }

  &__card-title-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--spacing-xs);
    margin-bottom: 2px;
  }

  &__card-desc {
    margin: var(--spacing-xs) 0 0;
    color: var(--color-text);
    line-height: 1.45;
  }

  &__meta {
    display: grid;
    grid-template-columns: repeat(auto-fit, minmax(140px, 1fr));
    gap: var(--spacing-xs);
    margin: var(--spacing-xs) 0 0;
    padding: var(--spacing-xs) 0;
    border-top: 1px solid var(--color-border);
    border-bottom: 1px solid var(--color-border);

    dt {
      font-size: 11px;
      color: var(--color-text-muted);
    }

    dd {
      margin: 2px 0 0;
      font-size: 13px;
      font-weight: 500;
    }
  }

  &__warn-inline {
    color: var(--color-action-primary);
    font-weight: 600;
  }

  &__areas-strip {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: var(--spacing-xs);
  }

  &__card-actions {
    display: flex;
    flex-wrap: wrap;
    gap: var(--spacing-xs);
    margin-top: var(--spacing-sm);
  }

  &__detail {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-md);
    position: sticky;
    top: var(--spacing-sm);
  }

  &__detail-head {
    display: flex;
    align-items: flex-start;
    gap: var(--spacing-sm);
  }

  &__detail-copy {
    flex: 1;
    min-width: 0;
  }

  &__purpose {
    line-height: 1.5;
  }

  &__section {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-xs);
    padding-top: var(--spacing-sm);
    border-top: 1px solid var(--color-border);
  }

  &__section-head {
    display: flex;
    align-items: baseline;
    justify-content: space-between;
    gap: var(--spacing-xs);
    flex-wrap: wrap;
  }

  &__secret-box {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: var(--spacing-xs) var(--spacing-sm);
    border-radius: var(--radius-md);
    background: var(--color-bg-subtle);
    border: 1px solid var(--color-border);
  }

  &__secret-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--spacing-2xs);
  }

  &__secret-label {
    font-size: 13px;
    font-weight: 500;
  }

  &__secret-mask,
  &__perm-code {
    font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    font-size: 12px;
    color: var(--color-text-muted);
    overflow-wrap: anywhere;
  }

  &__perm-group {
    display: flex;
    flex-direction: column;
    gap: 6px;
    padding: var(--spacing-xs);
    border: 1px solid var(--color-border);
    border-radius: var(--radius-md);
  }

  &__perm-group-head {
    display: flex;
    justify-content: space-between;
    align-items: center;
    font-size: 13px;
  }

  &__perm-row {
    display: flex;
    align-items: flex-start;
    gap: var(--spacing-xs);
  }

  &__perm-copy {
    min-width: 0;
    flex: 1;
  }

  &__perm-title {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    font-size: 13px;
  }

  &__mapping-list {
    display: flex;
    flex-direction: column;
    gap: var(--spacing-2xs);
  }

  &__mapping-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
    padding: var(--spacing-xs);
    border-radius: var(--radius-md);
    border: 1px solid var(--color-border);
  }

  &__mapping-fields {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
    font-size: 12px;
    overflow-wrap: anywhere;
  }

  &__mapping-note {
    flex-basis: 100%;
  }

  &__error-row {
    display: flex;
    flex-direction: column;
    gap: 4px;
    padding: var(--spacing-xs);
    border-radius: var(--radius-md);
    border: 1px solid var(--color-border-strong);
    background: var(--color-bg-subtle);

    &.is-resolved {
      opacity: 0.85;
      border-style: dashed;
    }
  }

  &__error-head {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--spacing-xs);
  }

  &__log {
    margin: 0;
    padding-left: 18px;
    display: flex;
    flex-direction: column;
    gap: 4px;
    font-size: 13px;
  }

  &__impact-list {
    margin: 6px 0 0;
    padding-left: 18px;
    display: flex;
    flex-direction: column;
    gap: 4px;
  }

  &__modal {
    max-width: min(520px, calc(100vw - 24px));
  }

  &__modal-actions {
    display: flex;
    flex-wrap: wrap;
    justify-content: flex-end;
    gap: var(--spacing-xs);
  }

  @media (max-width: 1024px) {
    &__workspace {
      grid-template-columns: 1fr;
    }

    &__detail {
      position: static;
    }
  }

  @media (max-width: 767px) {
    &__tabs {
      flex-direction: column;
    }

    &__tab {
      width: 100%;
      justify-content: flex-start;
      min-height: var(--layout-touch-target);
    }

    &__filter {
      flex: 1 1 100%;
      min-width: 0;
    }

    &__meta {
      grid-template-columns: 1fr 1fr;
    }

    &__modal-actions {
      flex-direction: column-reverse;
    }
  }
}
</style>
