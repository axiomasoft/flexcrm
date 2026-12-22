import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '~/core/contracts/problem.contracts'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { CellOperation, CellResult } from '~/core/api/cellTransport'
import type { Workspace } from '~/core/contracts/workspace'
import { useSessionStore } from '~/stores/session.store'
import { useShellStore } from '~/stores/shell.store'

vi.mock('~/components/ui/FxSheet.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxSheet',
      props: {
        show: Boolean,
        title: String,
        width: [Number, String],
        busy: Boolean,
      },
      emits: ['close', 'after-leave'],
      setup(props, { slots, emit }) {
        return () =>
          props.show
            ? create('div', { role: 'dialog', 'aria-label': props.title, class: 'fx-sheet-stub' }, [
                create('h2', props.title),
                create(
                  'button',
                  { type: 'button', 'data-sheet-close': '', onClick: () => emit('close') },
                  'Закрыть',
                ),
                slots.default?.(),
              ])
            : null
      },
    }),
  }
})
import FxSheetStub from '~/components/ui/FxSheet.vue'

vi.mock('~/components/ui/controls', async () => {
  const actual = await vi.importActual<typeof import('~/components/ui/controls')>(
    '~/components/ui/controls',
  )
  const { defineComponent, h } = await import('vue')
  const FakeSelect = defineComponent({
    name: 'FxSelect',
    inheritAttrs: true,
    props: {
      value: { type: [String, Number, Array], default: null },
      options: { type: Array, default: () => [] },
      placeholder: { type: String, default: '' },
      clearable: Boolean,
      filterable: Boolean,
      loading: Boolean,
      disabled: Boolean,
      virtualScroll: Boolean,
      menuProps: Object,
      nodeProps: Function,
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () =>
        h(
          'select',
          {
            ...attrs,
            value: props.value ?? '',
            disabled: props.disabled,
            onChange: (event: Event) => {
              const raw = (event.target as HTMLSelectElement).value
              const match = (props.options as Array<{ label: string; value: string | number }>).find(
                (opt) => String(opt.value) === raw,
              )
              emit('update:value', match ? match.value : raw || null)
            },
          },
          [
            h('option', { value: '' }, props.placeholder || '—'),
            ...(props.options as Array<{ label: string; value: string | number }>).map((opt) =>
              h('option', { value: String(opt.value) }, opt.label),
            ),
          ],
        )
    },
  })
  return { ...actual, FxSelect: FakeSelect }
})

import MemberSheet from '~/features/organization/MemberSheet.vue'
import TeamAccess from '~/features/organization/TeamAccess.vue'

const ACCOUNT_A = '01950000-0000-7000-8000-00000000aa01'
const COMPANY_A = '01950000-0000-7000-8000-00000000ca01'
const COMPANY_B = '01950000-0000-7000-8000-00000000cb02'
const ROLE_ADMIN = '01950000-0000-7000-8000-00000000ra01'
const ROLE_EMPLOYEE = '01950000-0000-7000-8000-00000000rb01'

const DEPT_SALES = '01950000-0000-7000-8000-00000000d001'
const DEPT_DEV = '01950000-0000-7000-8000-00000000d002'

const USER_1 = '01950000-0000-7000-8000-00000000e001'
const USER_2 = '01950000-0000-7000-8000-00000000e002'

const INV_1 = '01950000-0000-7000-8000-000000001001'
const INV_2 = '01950000-0000-7000-8000-000000001002'
const OP_1 = '01950000-0000-7000-8000-000000009001'

const ETAG_V1 = '"v1-aabbccdd"'
const PREVIEW_REF = 'a'.repeat(64)
const CAPS_HASH = 'b'.repeat(64)

function emptyMeta() {
  return { next_cursor: null, prev_cursor: null, has_more: false, limit: 10 }
}

function makeError(status: number, errorCode: string, message = `HTTP ${status}`) {
  return new ApiError({
    type: 'about:blank',
    title: errorCode,
    status,
    error_code: errorCode,
    detail: message,
  })
}

function perms(keys: string[]): CellResult<'access.effective_permissions'> {
  return {
    permissions: Object.fromEntries(
      keys.map((key) => [key, { data_scope: 'company', field_policy: {} }]),
    ),
    ui_capabilities_hash: CAPS_HASH,
  }
}

function invitationRow(
  overrides: Partial<CellResult<'org.invitations.index'>['data'][number]> = {},
) {
  return {
    id: INV_1,
    company_id: COMPANY_A,
    status: 'pending' as const,
    expires_at: '2026-12-30T12:00:00Z',
    delivery_status: 'sent' as const,
    etag: ETAG_V1,
    delivery_email: 'vera@example.org',
    target_role_id: ROLE_EMPLOYEE,
    department_id: DEPT_SALES,
    accepted_by_identity_id: null,
    ...overrides,
  }
}

function removalPreview(
  overrides: Partial<CellResult<'org.members.removal_preview'>> = {},
): CellResult<'org.members.removal_preview'> {
  return {
    previewRef: PREVIEW_REF,
    membershipETag: ETAG_V1,
    currentVersion: 1,
    companyId: COMPANY_A,
    canRemove: true,
    reasons: [],
    roles: ['Сотрудник'],
    impact: { departmentCount: 2, roleCount: 1, headCount: 0 },
    ...overrides,
  }
}

type CallHandler = (
  op: CellOperation,
  input: unknown,
  headers: Record<string, unknown>,
  signal?: AbortSignal,
) => Promise<unknown>

function seedSession(companyId = COMPANY_A, roleId = ROLE_ADMIN) {
  const session = useSessionStore()
  session.identity = {
    id: USER_1,
    email: 'admin@example.org',
    displayName: 'Анна Админ',
    fullName: 'Анна Админ',
    mfaEnabled: false,
    status: 'active',
  }
  session.accounts = [
    {
      account_id: ACCOUNT_A,
      company_id: COMPANY_A,
      name: 'Север',
      slug: 'north',
      status: 'active',
      role_id: ROLE_ADMIN,
      role_code: 'company_owner',
      role_name: 'Владелец',
    },
  ]
  session.activeAccountId = ACCOUNT_A
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  const shell = useShellStore()
  shell.bootstrap = {
    context: {
      account_id: ACCOUNT_A,
      company_id: companyId,
      company_name: companyId === COMPANY_A ? 'Север' : 'Юг',
      active_role_id: roleId,
      active_role_name: 'Владелец',
    },
  } as unknown as typeof shell.bootstrap
  return session
}

async function mountMemberSheet(handler: CallHandler) {
  const callSpy = vi.fn(handler)
  setApiRuntime({
    api: { call: callSpy } as unknown as Parameters<typeof setApiRuntime>[0]['api'],
    config: DEFAULT_RUNTIME_CONFIG,
  })
  const wrapper = mount(MemberSheet, {
    global: {
      stubs: {
        FxSheet: FxSheetStub,
      },
    },
  })
  await flushPromises()
  return { wrapper, callSpy }
}

function makeFakeClickEvent() {
  const button = document.createElement('button')
  document.body.appendChild(button)
  return { currentTarget: button } as unknown as MouseEvent
}

async function openInvites(wrapper: ReturnType<typeof mount>) {
  const btn = wrapper.findAll('button').find((b) => b.text().trim() === 'Приглашения')
  expect(btn).toBeTruthy()
  await btn!.trigger('click')
  await flushPromises()
}

function findButton(wrapper: ReturnType<typeof mount>, text: string) {
  return wrapper.findAll('button').find((b) => b.text().trim() === text)
}

function makeWorkspaceState(overrides: Partial<Workspace> = {}): Workspace {
  return {
    actor: USER_1,
    company: COMPANY_A,
    all_projects: true,
    chat_write: true,
    disk_write: true,
    task_submit: true,
    permissions: ['org.users.manage', 'access.assignments.manage'],
    users: [
      { id: USER_1, name: 'Анна Админ' },
      { id: USER_2, name: 'Борис Петров' },
    ],
    departments: [
      { id: DEPT_SALES, name: 'Продажи', parent_id: null, members: [USER_1] },
      { id: DEPT_DEV, name: 'Разработка', parent_id: null, members: [USER_2] },
    ],
    projects: [
      {
        id: '01950000-0000-7000-8000-00000000f001',
        title: 'CRM',
        drive_id: null,
        owner_user_id: USER_1,
        members: [USER_2],
      },
    ],
    roles: [
      { id: ROLE_ADMIN, code: 'company_owner', name: 'Владелец' },
      { id: ROLE_EMPLOYEE, code: 'employee', name: 'Сотрудник' },
    ],
    assignments: [
      {
        id: '01950000-0000-7000-8000-00000000a001',
        user_id: USER_1,
        role_id: ROLE_ADMIN,
        code: 'company_owner',
        name: 'Владелец',
        is_default: true,
        all_projects: true,
        chat_write: true,
        task_submit: true,
        disk_write: true,
      },
      {
        id: '01950000-0000-7000-8000-00000000a002',
        user_id: USER_2,
        role_id: ROLE_EMPLOYEE,
        code: 'employee',
        name: 'Сотрудник',
        is_default: true,
        all_projects: false,
        chat_write: true,
        task_submit: true,
        disk_write: false,
      },
    ],
    tasks: [],
    total: 0,
    size: 25,
    ...overrides,
  }
}

async function mountTeamAccess(workspaceHandler: (context: unknown, action: string, data: unknown, signal?: AbortSignal) => Promise<unknown>) {
  const workspaceSpy = vi.fn(workspaceHandler)
  const callSpy = vi.fn(async (op: CellOperation) => {
    if (op === 'access.effective_permissions') return perms(['org.member.edit', 'org.member.invite'])
    return {}
  })
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  setApiRuntime({
    api: {
      workspace: workspaceSpy,
      call: callSpy,
    } as unknown as Parameters<typeof setApiRuntime>[0]['api'],
    config: DEFAULT_RUNTIME_CONFIG,
    queryClient,
  })
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/admin/access', component: { template: '<div />' } },
      { path: '/admin/organization', component: { template: '<div />' } },
      { path: '/work/projects', component: { template: '<div />' } },
    ],
  })
  await router.push('/admin/access')
  await router.isReady()
  const wrapper = mount(TeamAccess, {
    props: { access: true },
    global: {
      plugins: [router, [VueQueryPlugin, { queryClient }]],
      stubs: {
        FxSheet: FxSheetStub,
        FxIcon: true,
        FxAvatar: true,
        FxSearchInput: defineComponent({
          name: 'FxSearchInput',
          props: { modelValue: String, placeholder: String },
          emits: ['update:modelValue'],
          setup(props, { emit }) {
            return () =>
              h('input', {
                type: 'search',
                value: props.modelValue ?? '',
                placeholder: props.placeholder,
                onInput: (e: Event) => emit('update:modelValue', (e.target as HTMLInputElement).value),
              })
          },
        }),
        AccessInspector: true,
        CompanyTree: true,
        NuxtLink: defineComponent({
          props: { to: String },
          setup(props, { slots }) {
            return () => h('a', { href: props.to }, slots.default?.())
          },
        }),
      },
    },
  })
  await flushPromises()
  return { wrapper, workspaceSpy, router }
}

function createMemoryStorage() {
  const data = new Map<string, string>()
  return {
    get length() { return data.size },
    clear: () => data.clear(),
    getItem: (key: string) => data.get(key) ?? null,
    key: (index: number) => [...data.keys()][index] ?? null,
    removeItem: (key: string) => { data.delete(key) },
    setItem: (key: string, value: string) => { data.set(key, String(value)) },
  }
}

describe('UI-37 organization members, invitations & offboarding', () => {
  beforeEach(() => {
    vi.stubGlobal('localStorage', createMemoryStorage())
    setActivePinia(createPinia())
    seedSession()
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
    document.body.innerHTML = ''
  })

  describe('MemberSheet invitations', () => {
    it('hides invite launcher without org.member.invite and fails closed on 403', async () => {
      const { wrapper: readOnly } = await mountMemberSheet(async (op) => {
        if (op === 'access.effective_permissions') return perms(['org.member.view'])
        return {}
      })
      expect(findButton(readOnly, 'Приглашения')).toBeUndefined()
      expect(readOnly.emitted('revoked')).toBeUndefined()

      const { wrapper: denied } = await mountMemberSheet(async (op) => {
        if (op === 'access.effective_permissions') throw makeError(403, 'forbidden')
        return {}
      })
      expect(findButton(denied, 'Приглашения')).toBeUndefined()
      expect(denied.emitted('revoked')).toHaveLength(1)
    })

    it('blocks duplicate pending email client-side and validates email format without submitting', async () => {
      const storeCalls: unknown[] = []
      const { wrapper } = await mountMemberSheet(async (op, input) => {
        if (op === 'access.effective_permissions') return perms(['org.member.invite', 'org.member.edit'])
        if (op === 'org.invitations.index') {
          return { data: [invitationRow({ delivery_email: 'vera@example.org', status: 'pending' })], meta: emptyMeta() }
        }
        if (op === 'org.invitations.role_options') {
          return { data: [{ id: ROLE_EMPLOYEE, label: 'Сотрудник' }] }
        }
        if (op === 'org.departments.index') {
          return { data: [{ id: DEPT_SALES, name: 'Продажи' }], meta: emptyMeta() }
        }
        if (op === 'org.invitations.store') {
          storeCalls.push(input)
          return { id: INV_2, operationId: OP_1, status: 'pending', delivery_status: 'sent' }
        }
        return {}
      })

      await openInvites(wrapper)
      expect(wrapper.text()).toContain('ссылка-токен не раскрывается в интерфейсе')

      const emailInput = wrapper.find('input[placeholder="name@example.org"]')
      const roleSelect = wrapper.find('select[aria-label="Назначаемая роль"]')
      await roleSelect.setValue(ROLE_EMPLOYEE)

      await emailInput.setValue('not-an-email')
      await wrapper.find('form').trigger('submit.prevent')
      await flushPromises()
      expect(wrapper.text()).toContain('Проверьте адрес электронной почты.')
      expect(storeCalls).toHaveLength(0)

      await emailInput.setValue('  VERA@Example.org ')
      await wrapper.find('form').trigger('submit.prevent')
      await flushPromises()
      expect(wrapper.text()).toContain('На этот адрес уже есть активное приглашение')
      expect((emailInput.element as HTMLInputElement).value).toBe('  VERA@Example.org ')
      expect(storeCalls).toHaveLength(0)
    })

    it('preserves input on 409/402 errors and keeps existing invitations list visible', async () => {
      let attempt = 0
      const { wrapper } = await mountMemberSheet(async (op) => {
        if (op === 'access.effective_permissions') return perms(['org.member.invite'])
        if (op === 'org.invitations.index') {
          return { data: [invitationRow({ delivery_email: 'existing@example.org' })], meta: emptyMeta() }
        }
        if (op === 'org.invitations.role_options') {
          return { data: [{ id: ROLE_EMPLOYEE, label: 'Сотрудник' }] }
        }
        if (op === 'org.departments.index') {
          return { data: [{ id: DEPT_SALES, name: 'Продажи' }], meta: emptyMeta() }
        }
        if (op === 'org.invitations.store') {
          attempt++
          if (attempt === 1) throw makeError(409, 'invitation_exists')
          throw makeError(402, 'seat_limit_reached')
        }
        return {}
      })

      await openInvites(wrapper)
      const emailInput = wrapper.find('input[placeholder="name@example.org"]')
      await emailInput.setValue('new@example.org')
      await wrapper.find('select[aria-label="Назначаемая роль"]').setValue(ROLE_EMPLOYEE)
      await wrapper.find('select[aria-label="Отдел приглашения"]').setValue(DEPT_SALES)

      await wrapper.find('form').trigger('submit.prevent')
      await flushPromises()
      expect(wrapper.text()).toContain('Приглашение на этот адрес уже существует')
      expect(wrapper.text()).toContain('existing@example.org')
      expect((emailInput.element as HTMLInputElement).value).toBe('new@example.org')
      expect((wrapper.find('select[aria-label="Назначаемая роль"]').element as HTMLSelectElement).value).toBe(ROLE_EMPLOYEE)
      expect((wrapper.find('select[aria-label="Отдел приглашения"]').element as HTMLSelectElement).value).toBe(DEPT_SALES)

      await wrapper.find('form').trigger('submit.prevent')
      await flushPromises()
      expect(wrapper.text()).toContain('Нет свободных мест.')
      expect((emailInput.element as HTMLInputElement).value).toBe('new@example.org')
    })

    it('guards against double-click and replays uncertain 503 invite with the same idempotencyKey', async () => {
      const idempotencyKeys: string[] = []
      let resolveFirst!: () => void
      const firstGate = new Promise<void>((resolve) => { resolveFirst = resolve })
      let storeAttempt = 0
      const { wrapper } = await mountMemberSheet(async (op, _input, headers) => {
        if (op === 'access.effective_permissions') return perms(['org.member.invite'])
        if (op === 'org.invitations.index') return { data: [], meta: emptyMeta() }
        if (op === 'org.invitations.role_options') {
          return { data: [{ id: ROLE_EMPLOYEE, label: 'Сотрудник' }] }
        }
        if (op === 'org.departments.index') return { data: [], meta: emptyMeta() }
        if (op === 'org.invitations.store') {
          idempotencyKeys.push(String(headers.idempotencyKey))
          storeAttempt++
          if (storeAttempt === 1) {
            await firstGate
            throw makeError(503, 'upstream_unavailable')
          }
          return { id: INV_2, operationId: OP_1, status: 'pending', delivery_status: 'sent' }
        }
        return {}
      })

      await openInvites(wrapper)
      const emailInput = wrapper.find('input[placeholder="name@example.org"]')
      await emailInput.setValue('retry@example.org')
      await wrapper.find('select[aria-label="Назначаемая роль"]').setValue(ROLE_EMPLOYEE)

      await wrapper.find('form').trigger('submit.prevent')
      await wrapper.find('form').trigger('submit.prevent')
      expect(idempotencyKeys).toHaveLength(1)

      resolveFirst()
      await flushPromises()
      expect(wrapper.text()).toContain('Ответ не подтверждён. Повторите проверку той же операции.')
      expect((emailInput.element as HTMLInputElement).value).toBe('retry@example.org')

      const retryBtn = findButton(wrapper, 'Проверить результат')
      expect(retryBtn).toBeTruthy()
      await retryBtn!.trigger('click')
      await flushPromises()

      expect(idempotencyKeys).toHaveLength(2)
      expect(idempotencyKeys[1]).toBe(idempotencyKeys[0])
      expect(wrapper.text()).toContain('Приглашение создано.')
      expect((emailInput.element as HTMLInputElement).value).toBe('')
    })

    it('supports resend (only for failed/sent), revoke, email correction and status filtering', async () => {
      let currentStatus = 'pending'
      const calls: Array<{ op: CellOperation; ifMatch?: unknown; input?: unknown }> = []
      const { wrapper } = await mountMemberSheet(async (op, input, headers) => {
        if (op === 'access.effective_permissions') return perms(['org.member.invite'])
        if (op === 'org.invitations.role_options') {
          return { data: [{ id: ROLE_EMPLOYEE, label: 'Сотрудник' }] }
        }
        if (op === 'org.departments.index') return { data: [], meta: emptyMeta() }
        if (op === 'org.invitations.index') {
          calls.push({ op, input })
          if (currentStatus === 'revoked') {
            return { data: [invitationRow({ id: INV_2, status: 'revoked', delivery_email: 'old@example.org' })], meta: emptyMeta() }
          }
          return {
            data: [
              invitationRow({ id: INV_1, delivery_status: 'failed', delivery_email: 'typo@example.org' }),
              invitationRow({ id: INV_2, delivery_status: 'unconfirmed', delivery_email: 'wait@example.org' }),
            ],
            meta: emptyMeta(),
          }
        }
        if (op === 'org.invitations.resend') {
          calls.push({ op, ifMatch: headers.ifMatch, input })
          return { id: INV_1, status: 'pending', delivery_status: 'sent' }
        }
        if (op === 'org.invitations.revoke') {
          calls.push({ op, ifMatch: headers.ifMatch, input })
          return {}
        }
        return {}
      })

      await openInvites(wrapper)
      // Only failed/sent invite gets a resend button (unconfirmed does not).
      expect(wrapper.findAll('button').filter((b) => b.text().trim() === 'Отправить повторно')).toHaveLength(1)

      await findButton(wrapper, 'Отправить повторно')!.trigger('click')
      await flushPromises()
      expect(calls.find((c) => c.op === 'org.invitations.resend')?.ifMatch).toBe(ETAG_V1)
      expect(wrapper.text()).toContain('Приглашение отправлено повторно.')

      await findButton(wrapper, 'Исправить адрес')!.trigger('click')
      await flushPromises()
      expect(calls.find((c) => c.op === 'org.invitations.revoke')?.ifMatch).toBe(ETAG_V1)
      expect(wrapper.text()).toContain('Старая ссылка отозвана. Исправьте адрес и отправьте новое приглашение.')
      expect((wrapper.find('input[placeholder="name@example.org"]').element as HTMLInputElement).value).toBe('typo@example.org')

      currentStatus = 'revoked'
      await wrapper.find('select[aria-label="Статус приглашения"]').setValue('revoked')
      await flushPromises()
      expect(wrapper.text()).toContain('old@example.org')
      expect(wrapper.text()).toContain('Отозвано')
    })
  })

  describe('MemberSheet offboarding & isolation', () => {
    it('shows separate member view without invite form, names employee in confirmation, and avoids window.confirm', async () => {
      const confirmSpy = vi.fn(() => true)
      vi.stubGlobal('confirm', confirmSpy)
      const removeCalls: Array<{ input: unknown; ifMatch: unknown }> = []
      const { wrapper } = await mountMemberSheet(async (op, input, headers) => {
        if (op === 'access.effective_permissions') return perms(['org.member.invite', 'org.member.edit'])
        if (op === 'org.users.index') {
          return {
            data: [{ id: USER_2, full_name: 'Борис Петров', currentVersion: 1, status: 'active' }],
            meta: emptyMeta(),
          }
        }
        if (op === 'org.members.removal_preview') return removalPreview()
        if (op === 'org.companies.members.remove') {
          removeCalls.push({ input, ifMatch: headers.ifMatch })
          return {}
        }
        return {}
      })

      const vm = wrapper.vm as unknown as {
        open: (e: MouseEvent, p: CellResult<'org.users.index'>['data'][number], d: { id: string; name: string; etag: string }) => void
      }
      vm.open(makeFakeClickEvent(), { id: USER_2, full_name: 'Борис Петров', currentVersion: 1 }, {
        id: DEPT_SALES, name: 'Продажи', etag: ETAG_V1,
      })
      await flushPromises()

      // Separate forms: invitations list must not appear inside member exit sheet.
      expect(wrapper.text()).not.toContain('Приглашения компании')
      expect(wrapper.text()).toContain('Отдел · Продажи')
      expect(wrapper.text()).toContain('Назначения ролей · 1')
      expect(wrapper.text()).toContain('Передача дел (задач и сделок), отключение интеграций')

      await findButton(wrapper, 'Исключить из компании')!.trigger('click')
      await flushPromises()
      expect(wrapper.text()).toContain('Исключить сотрудника «Борис Петров» из компании?')

      // Cancel returns cleanly without removing.
      await findButton(wrapper, 'Отмена')!.trigger('click')
      await flushPromises()
      expect(removeCalls).toHaveLength(0)

      await findButton(wrapper, 'Исключить из компании')!.trigger('click')
      await flushPromises()
      await findButton(wrapper, 'Подтвердить исключение')!.trigger('click')
      await flushPromises()

      expect(confirmSpy).not.toHaveBeenCalled()
      expect(removeCalls).toEqual([
        { input: { id: COMPANY_A, user_id: USER_2, previewRef: PREVIEW_REF }, ifMatch: ETAG_V1 },
      ])
      expect(wrapper.emitted('removed')).toHaveLength(1)
      expect(wrapper.text()).toContain('Сотрудник исключён из компании.')
    })

    it('shows blocker reasons when member cannot be removed and hides admin controls for restricted viewers', async () => {
      const { wrapper: blocked } = await mountMemberSheet(async (op) => {
        if (op === 'access.effective_permissions') return perms(['org.member.edit'])
        if (op === 'org.users.index') {
          return { data: [{ id: USER_2, full_name: 'Ольга Руководитель', currentVersion: 1 }], meta: emptyMeta() }
        }
        if (op === 'org.members.removal_preview') {
          return removalPreview({ canRemove: false, reasons: ['last_company_owner', 'reassign_department_head'] })
        }
        return {}
      })
      ;(blocked.vm as unknown as { open: (e: MouseEvent, p: unknown) => void }).open(
        makeFakeClickEvent(),
        { id: USER_2, full_name: 'Ольга Руководитель', currentVersion: 1 },
      )
      await flushPromises()
      expect(blocked.text()).toContain('Назначьте другого владельца компании.')
      expect(blocked.text()).toContain('Сначала смените руководителя отдела.')
      expect(findButton(blocked, 'Исключить из компании')).toBeUndefined()

      const { wrapper: restricted } = await mountMemberSheet(async (op) => {
        if (op === 'access.effective_permissions') return perms(['org.member.view'])
        if (op === 'org.users.index') {
          return { data: [{ id: USER_2, full_name: 'Ольга Руководитель' }], meta: emptyMeta() }
        }
        return {}
      })
      ;(restricted.vm as unknown as { open: (e: MouseEvent, p: unknown) => void }).open(
        makeFakeClickEvent(),
        { id: USER_2, full_name: 'Ольга Руководитель' },
      )
      await flushPromises()
      expect(restricted.text()).toContain('Ольга Руководитель')
      expect(restricted.text()).not.toContain('Исключить из компании')
      expect(restricted.text()).not.toContain('Приглашения')
      expect(restricted.text()).not.toContain('API не подключён')
    })

    it('fails closed on 403 during removal and isolates state on queryScope change', async () => {
      const session = useSessionStore()
      let failRemove403 = true
      let lateResolve!: (value: unknown) => void
      const { wrapper, callSpy } = await mountMemberSheet(async (op) => {
        if (op === 'access.effective_permissions') return perms(['org.member.edit', 'org.member.invite'])
        if (op === 'org.users.index') {
          return { data: [{ id: USER_2, full_name: 'Борис Петров', currentVersion: 1 }], meta: emptyMeta() }
        }
        if (op === 'org.members.removal_preview') return removalPreview()
        if (op === 'org.companies.members.remove' && failRemove403) {
          throw makeError(403, 'forbidden')
        }
        if (op === 'org.invitations.index') {
          return new Promise((resolve) => { lateResolve = resolve })
        }
        if (op === 'org.invitations.role_options') {
          return { data: [{ id: ROLE_EMPLOYEE, label: 'Сотрудник' }] }
        }
        if (op === 'org.departments.index') return { data: [], meta: emptyMeta() }
        return {}
      })

      ;(wrapper.vm as unknown as { open: (e: MouseEvent, p: unknown) => void }).open(
        makeFakeClickEvent(),
        { id: USER_2, full_name: 'Борис Петров', currentVersion: 1 },
      )
      await flushPromises()
      await findButton(wrapper, 'Исключить из компании')!.trigger('click')
      await flushPromises()
      await findButton(wrapper, 'Подтвердить исключение')!.trigger('click')
      await flushPromises()

      expect(wrapper.emitted('revoked')).toHaveLength(1)
      expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
      expect(wrapper.text()).toContain('Действие недоступно в текущей компании.')

      // Switching queryScope resets and reloads permissions for the new company.
      failRemove403 = false
      session.activeCompanyId = COMPANY_B
      session.invalidateContext()
      await nextTick()
      await flushPromises()
      expect(callSpy.mock.calls.filter(([op]) => op === 'access.effective_permissions').length).toBeGreaterThanOrEqual(2)

      // Open invite sheet and switch scope before response resolves: late response is ignored.
      await openInvites(wrapper)
      session.activeRoleId = ROLE_EMPLOYEE
      session.invalidateContext()
      await nextTick()
      lateResolve({ data: [invitationRow({ delivery_email: 'leaked@company-a.org' })], meta: emptyMeta() })
      await flushPromises()
      expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
      expect(wrapper.text()).not.toContain('leaked@company-a.org')
    })
  })

  describe('TeamAccess access mode', () => {
    it('filters employees by department and search, avoids window.confirm, and preserves input on error', async () => {
      const confirmSpy = vi.fn(() => true)
      vi.stubGlobal('confirm', confirmSpy)
      const operations: string[] = []
      let employeeAttempts = 0
      const { wrapper } = await mountTeamAccess(async (_ctx, action, data) => {
        if (action === 'view') return makeWorkspaceState()
        if (action === 'employee') {
          operations.push((data as { operation: string }).operation)
          employeeAttempts++
          if (employeeAttempts === 1) throw makeError(500, 'server_error')
          return { ok: true }
        }
        return {}
      })

      expect(wrapper.text()).toContain('Анна Админ')
      expect(wrapper.text()).toContain('Борис Петров')
      expect(wrapper.text()).toContain('Структура компании')

      await wrapper.find('select[aria-label="Отдел"]').setValue(DEPT_DEV)
      await flushPromises()
      expect(wrapper.text()).not.toContain('Анна Админ')
      expect(wrapper.text()).toContain('Борис Петров')

      await findButton(wrapper, 'Добавить сотрудника')!.trigger('click')
      await flushPromises()
      const nameInput = wrapper.find('input[aria-label="Имя и фамилия"]')
      const emailInput = wrapper.find('input[aria-label="Электронная почта"]')
      const passInput = wrapper.find('input[aria-label="Пароль для локального входа"]')
      await nameInput.setValue('Новый Сотрудник')
      await emailInput.setValue('new@company.ru')
      await passInput.setValue('StrongPassword123!')

      // Closing modified form triggers inline warning instead of window.confirm.
      await findButton(wrapper, 'Отмена')!.trigger('click')
      await flushPromises()
      expect(confirmSpy).not.toHaveBeenCalled()
      expect(wrapper.text()).toContain('Есть несохранённые изменения. Закрыть форму без сохранения?')

      await findButton(wrapper, 'Продолжить')!.trigger('click')
      await flushPromises()
      expect((nameInput.element as HTMLInputElement).value).toBe('Новый Сотрудник')

      // Failed submit keeps input and reuses the same operation key on retry.
      await wrapper.find('form').trigger('submit.prevent')
      await flushPromises()
      expect((nameInput.element as HTMLInputElement).value).toBe('Новый Сотрудник')
      await wrapper.find('form').trigger('submit.prevent')
      await flushPromises()

      expect(operations).toHaveLength(2)
      expect(operations[1]).toBe(operations[0])
      expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    })

    it('fails closed on 403 during workspace load and on 403 during save, resetting on queryScope change', async () => {
      const session = useSessionStore()
      const { wrapper } = await mountTeamAccess(async (_ctx, action) => {
        if (action === 'view') throw makeError(403, 'forbidden')
        return {}
      })
      expect(wrapper.text()).toContain('Нет доступа в текущей рабочей области.')
      expect(findButton(wrapper, 'Добавить сотрудника')).toBeUndefined()
      expect(wrapper.text()).not.toContain('Борис Петров')

      let denySave = true
      const { wrapper: saveDenied } = await mountTeamAccess(async (_ctx, action) => {
        if (action === 'view') return makeWorkspaceState()
        if (action === 'employee' && denySave) throw makeError(403, 'forbidden')
        return { ok: true }
      })
      await findButton(saveDenied, 'Добавить сотрудника')!.trigger('click')
      await flushPromises()
      await saveDenied.find('input[aria-label="Имя и фамилия"]').setValue('Тест')
      await saveDenied.find('input[aria-label="Электронная почта"]').setValue('test@company.ru')
      await saveDenied.find('input[aria-label="Пароль для локального входа"]').setValue('StrongPassword123!')
      await saveDenied.find('form').trigger('submit.prevent')
      await flushPromises()

      expect(saveDenied.text()).toContain('Нет доступа в текущей рабочей области.')
      expect(saveDenied.find('[role="dialog"]').exists()).toBe(false)
      expect(findButton(saveDenied, 'Добавить сотрудника')).toBeUndefined()

      denySave = false
      session.activeCompanyId = COMPANY_B
      session.invalidateContext()
      await nextTick()
      await flushPromises()
      expect(saveDenied.text()).not.toContain('Нет доступа в текущей рабочей области.')
    })
  })
})
