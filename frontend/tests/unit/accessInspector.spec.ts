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
  const { defineComponent: def, h: create } = await import('vue')
  const FakeSelect = def({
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
        create(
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
            create('option', { value: '' }, props.placeholder || '—'),
            ...(props.options as Array<{ label: string; value: string | number }>).map((opt) =>
              create('option', { value: String(opt.value) }, opt.label),
            ),
          ],
        )
    },
  })
  const FakeTextField = def({
    name: 'FxTextField',
    props: {
      value: { type: String, default: '' },
      placeholder: { type: String, default: '' },
      disabled: Boolean,
      clearable: Boolean,
      maxlength: Number,
      inputProps: { type: Object, default: () => ({}) },
    },
    emits: ['update:value'],
    setup(props, { emit }) {
      return () =>
        create('input', {
          ...props.inputProps,
          type: 'text',
          value: props.value ?? '',
          placeholder: props.placeholder,
          disabled: props.disabled,
          onInput: (event: Event) =>
            emit('update:value', (event.target as HTMLInputElement).value),
        })
    },
  })
  return { ...actual, FxSelect: FakeSelect, FxTextField: FakeTextField }
})

import AccessInspector from '~/features/organization/AccessInspector.vue'
import TeamAccess from '~/features/organization/TeamAccess.vue'

const ACCOUNT_A = '01950000-0000-7000-8000-00000000aa01'
const COMPANY_A = '01950000-0000-7000-8000-00000000ca01'
const COMPANY_B = '01950000-0000-7000-8000-00000000cb02'
const ROLE_ADMIN = '01950000-0000-7000-8000-00000000ra01'
const ROLE_OBSERVER = '01950000-0000-7000-8000-00000000rb01'

const DEPT_SALES = '01950000-0000-7000-8000-00000000d001'
const USER_ANNA = '01950000-0000-7000-8000-00000000e001'
const USER_BORIS = '01950000-0000-7000-8000-00000000e002'
const ASSIGNMENT_1 = '01950000-0000-7000-8000-00000000a001'
const ASSIGNMENT_TAG = `"assignment-${'c'.repeat(64)}"`
const CAPS_HASH = 'b'.repeat(64)

function emptyMeta() {
  return { next_cursor: null, prev_cursor: null, has_more: false, limit: 100 }
}

function makeError(
  status: number,
  errorCode: string,
  detail = `HTTP ${status}`,
  errors?: Record<string, string[]>,
) {
  return new ApiError({
    type: 'about:blank',
    title: errorCode,
    status,
    error_code: errorCode,
    detail,
    errors,
  })
}

function perms(
  entries: Record<string, { data_scope?: string; field_policy?: Record<string, unknown> }>,
): CellResult<'access.effective_permissions'> {
  return {
    permissions: Object.fromEntries(
      Object.entries(entries).map(([k, v]) => [
        k,
        { data_scope: v.data_scope ?? 'company', field_policy: v.field_policy ?? {} },
      ]),
    ),
    ui_capabilities_hash: CAPS_HASH,
  }
}

function fullTrace(
  deniedStage?: 'Tariff' | 'ActiveRole' | 'RBAC' | 'FLS' | 'ACL' | 'RLS',
  denyReason?: CellResult<'access.explain'>['deny_reason'],
): CellResult<'access.explain'>['trace'] {
  const stages: Array<'Tariff' | 'ActiveRole' | 'RBAC' | 'FLS' | 'ACL' | 'RLS'> = [
    'Tariff',
    'ActiveRole',
    'RBAC',
    'FLS',
    'ACL',
    'RLS',
  ]
  let hitDeny = false
  return stages.map((stage) => {
    if (hitDeny) return { stage, status: 'skipped' as const, deny_reason: null }
    if (stage === deniedStage) {
      hitDeny = true
      return { stage, status: 'denied' as const, deny_reason: denyReason ?? 'rbac_denied' }
    }
    return { stage, status: 'passed' as const, deny_reason: null }
  })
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

function seedSession() {
  const session = useSessionStore()
  session.identity = { id: USER_ANNA, email: 'anna@example.org', name: 'Анна Админ' } as never
  session.activeAccountId = ACCOUNT_A
  session.activeCompanyId = COMPANY_A
  session.activeRoleId = ROLE_ADMIN
  session.sessionEpoch = 1
  session.contextEpoch = 1
  const shell = useShellStore()
  shell.bootstrap = {
    context: {
      company_id: COMPANY_A,
      company_name: 'Бюро Север',
      active_role_id: ROLE_ADMIN,
      active_role_name: 'Администратор',
      switchable_roles: [],
    },
  } as never
}

function findButton(wrapper: ReturnType<typeof mount>, text: string) {
  return wrapper.findAll('button').find((b) => b.text().trim() === text)
}

type CallHandler = (
  op: CellOperation,
  input: unknown,
  headers: Record<string, unknown>,
  signal?: AbortSignal,
) => Promise<unknown>

async function mountInspector(handler: CallHandler) {
  const callSpy = vi.fn(handler)
  const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  setApiRuntime({
    api: { call: callSpy } as unknown as Parameters<typeof setApiRuntime>[0]['api'],
    config: DEFAULT_RUNTIME_CONFIG,
    queryClient,
  })
  const wrapper = mount(AccessInspector, {
    global: {
      plugins: [[VueQueryPlugin, { queryClient }]],
      stubs: {
        FxSheet: FxSheetStub,
        FxIcon: true,
      },
    },
  })
  await flushPromises()
  return { wrapper, callSpy }
}

async function openAndSelect(
  wrapper: ReturnType<typeof mount>,
  opts: { user?: string; role?: string; object?: string } = {},
) {
  await findButton(wrapper, 'Проверить доступ')!.trigger('click')
  await flushPromises()
  if (opts.user) await wrapper.find('select[aria-label="Сотрудник"]').setValue(opts.user)
  if (opts.role) await wrapper.find('select[aria-label="Рабочая роль"]').setValue(opts.role)
  if (opts.object) await wrapper.find('select[aria-label="Объект"]').setValue(opts.object)
  await flushPromises()
}

function baseHandler(overrides?: Partial<Record<CellOperation, (input: unknown, headers: Record<string, unknown>, signal?: AbortSignal) => Promise<unknown> | unknown>>): CallHandler {
  return async (op, input, headers, signal) => {
    if (overrides?.[op]) return await overrides[op]!(input, headers, signal)
    switch (op) {
      case 'access.effective_permissions':
        return perms({
          'access.audit.explain': { data_scope: 'company' },
          'access.assignments.manage': { data_scope: 'company' },
          'org.department.view': { data_scope: 'department_tree' },
          'crm.deal.view': { data_scope: 'own', field_policy: { amount: 'hidden' } },
        })
      case 'access.roles.index':
        return {
          data: [
            { id: ROLE_ADMIN, company_id: COMPANY_A, name: 'Администратор', is_archived: false },
            { id: ROLE_OBSERVER, company_id: COMPANY_A, name: 'Наблюдатель', is_archived: false },
          ],
        }
      case 'org.users.index':
        return {
          data: [
            { id: USER_ANNA, full_name: 'Анна Админ' },
            { id: USER_BORIS, full_name: 'Борис Петров' },
          ],
          meta: emptyMeta(),
        }
      case 'org.departments.index':
        return {
          data: [{ id: DEPT_SALES, name: 'Продажи' }],
          meta: emptyMeta(),
        }
      default:
        return {}
    }
  }
}

describe('UI-38 access matrix and explanation inspector', () => {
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

  it('renders full allow explanation with scope, origin, grantor and 6-stage trace', async () => {
    const { wrapper } = await mountInspector(
      baseHandler({
        'access.explain': () => ({
          allowed: true,
          deny_reason: null,
          scope: 'department_tree',
          origin: 'manual',
          granted_by_principal_id: USER_ANNA,
          expires_at: null,
          trace: fullTrace(),
        }),
      }),
    )

    await openAndSelect(wrapper, { user: USER_BORIS, role: ROLE_OBSERVER, object: DEPT_SALES })
    await findButton(wrapper, 'Проверить право')!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Доступ разрешён')
    expect(wrapper.text()).toContain('Отдел и подотделы')
    expect(wrapper.text()).toContain('Назначено вручную')
    expect(wrapper.text()).toContain('Выдал: Анна Админ.')
    expect(wrapper.text()).toContain('Без ограничения срока.')
    expect(wrapper.findAll('.trace-step')).toHaveLength(6)
    expect(wrapper.text()).toContain('Тариф')
    expect(wrapper.text()).toContain('Права роли (RBAC)')
    expect(wrapper.text()).toContain('Граница компании (RLS)')
  })

  it('explains deny reasons clearly and marks denied/skipped stages in trace', async () => {
    const { wrapper } = await mountInspector(
      baseHandler({
        'access.explain': () => ({
          allowed: false,
          deny_reason: 'fls_denied',
          trace: fullTrace('FLS', 'fls_denied'),
        }),
      }),
    )

    await openAndSelect(wrapper, { user: USER_BORIS, role: ROLE_OBSERVER, object: DEPT_SALES })
    await findButton(wrapper, 'Проверить право')!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Доступ закрыт')
    expect(wrapper.text()).toContain('Роль не открывает это поле.')
    const text = wrapper.find('.trace-list').text()
    expect(text).toContain('Пройдено')
    expect(text).toContain('Отказ')
    expect(text).toContain('Пропущено')
  })

  it.each(['.matrix-desktop', '.matrix-mobile'])('explains a field denial from a permitted action in %s', async (layout) => {
    const { wrapper, callSpy } = await mountInspector(baseHandler({
      'access.effective_permissions': () => perms({
        'access.audit.explain': {},
        'org.department.view': { field_policy: { default_mode: 'read_only' } },
        'org.department.edit': { field_policy: {} },
      }),
      'access.explain': () => ({
        allowed: false, deny_reason: 'fls_denied', trace: fullTrace('FLS', 'fls_denied'),
      }),
    }))
    await openAndSelect(wrapper, { user: USER_BORIS, role: ROLE_OBSERVER, object: DEPT_SALES })
    await wrapper.get('input[aria-label="Поле"]').setValue('head_user_id')
    const matrix = wrapper.get(layout)
    expect(matrix.text()).not.toContain('Без ограничений')
    expect(matrix.text()).toContain('По умолчанию поля скрыты')
    expect(matrix.text()).toContain('только чтение')
    await matrix.get('button[aria-label="Проверить право «Изменить отдел»"]').trigger('click')
    await flushPromises()
    expect(callSpy).toHaveBeenLastCalledWith('access.explain', {
      subject_id: USER_BORIS, role_id: ROLE_OBSERVER, resource_id: DEPT_SALES,
      resource_type: 'org_department', capability: 'org.department.edit', field: 'head_user_id',
    }, expect.anything(), expect.any(AbortSignal))
    const stages = wrapper.findAll('.trace-step')
    expect(stages[2]!.text()).toContain('Пройдено')
    expect(stages[3]!.text()).toContain('Роль не открывает это поле.')
    expect(wrapper.text()).toContain('Доступ закрыт')
  })

  it('hides management commands for read-only auditor and filters effective permissions matrix', async () => {
    const { wrapper } = await mountInspector(
      baseHandler({
        'access.effective_permissions': () =>
          perms({
            'access.audit.explain': { data_scope: 'company' },
            'crm.deal.view': { data_scope: 'own', field_policy: { amount: 'hidden' } },
          }),
      }),
    )

    await openAndSelect(wrapper)
    expect(findButton(wrapper, 'Проверить выдачу')).toBeUndefined()
    expect(findButton(wrapper, 'Проверить отзыв')).toBeUndefined()
    // Without org.department.view, department actions are hidden and object defaults to employees
    expect(wrapper.find('select[aria-label="Действие"]').exists()).toBe(false)

    // Effective permissions matrix renders search, domain filter, and field policy
    const matrix = wrapper.find('details.matrix-panel')
    expect(matrix.exists()).toBe(true)
    expect(matrix.text()).toContain('crm.deal.view')
    expect(matrix.text()).toContain('amount: hidden')
    expect(matrix.find('.matrix-mobile').exists()).toBe(true)

    await matrix.find('select[aria-label="Раздел прав"]').setValue('crm')
    await flushPromises()
    expect(matrix.text()).toContain('crm.deal.view')
    expect(matrix.text()).not.toContain('access.audit.explain')

    await matrix.find('input[aria-label="Поиск права"]').setValue('nonexistent')
    await flushPromises()
    expect(matrix.text()).toContain('Права не найдены')

    await findButton(wrapper, 'Сбросить фильтры')!.trigger('click')
    await flushPromises()
    expect(matrix.text()).toContain('access.audit.explain')
  })

  it('shows before/after comparison on preview, guards double-click, and reuses idempotency key on unknown outcome', async () => {
    let storeAttempts = 0
    const seenKeys: string[] = []
    let resolveStore!: () => void
    const { wrapper } = await mountInspector(
      baseHandler({
        'access.assignments.preview': () => ({
          change: 'grant',
          ifMatch: ASSIGNMENT_TAG,
          assignmentId: null,
          remaining: ['share'],
        }),
        'access.assignments.store': async (_input, headers) => {
          storeAttempts++
          seenKeys.push(String(headers.idempotencyKey))
          if (storeAttempts === 1) {
            await new Promise<void>((resolve) => {
              resolveStore = resolve
            })
            throw makeError(500, 'command_in_progress', 'В процессе')
          }
          return {
            company_id: COMPANY_A,
            user_id: USER_BORIS,
            role_id: ROLE_OBSERVER,
            assignment_id: ASSIGNMENT_1,
            access_epoch: 2,
          }
        },
        'access.explain': () => ({
          allowed: true,
          deny_reason: null,
          scope: 'company',
          origin: 'manual',
          expires_at: null,
          trace: fullTrace(),
        }),
      }),
    )

    await openAndSelect(wrapper, { user: USER_BORIS, role: ROLE_OBSERVER, object: DEPT_SALES })
    await findButton(wrapper, 'Проверить выдачу')!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Выдача роли')
    expect(wrapper.text()).toContain('Было')
    expect(wrapper.text()).toContain('Станет')
    expect(wrapper.text()).toContain('Роль не назначена в компании.')
    expect(wrapper.text()).toContain('Доступ по приглашению сохранится.')

    const confirmBtn = findButton(wrapper, 'Назначить роль')!
    await confirmBtn.trigger('click')
    await confirmBtn.trigger('click')
    expect(storeAttempts).toBe(1)

    resolveStore()
    await flushPromises()

    expect(wrapper.text()).toContain('Ответ не получен. Проверьте результат той же командой.')
    const retryBtn = findButton(wrapper, 'Проверить результат')!
    expect(retryBtn).toBeDefined()
    await retryBtn.trigger('click')
    await flushPromises()

    expect(storeAttempts).toBe(2)
    expect(seenKeys[1]).toBe(seenKeys[0])
    expect(wrapper.text()).toContain('Роль назначена.')
    expect(wrapper.text()).toContain('Доступ разрешён')
    expect(wrapper.emitted('changed')).toHaveLength(1)
  })

  it.each(['grant', 'revoke'])('retries only the explanation after a confirmed %s', async (change) => {
    const grant = change === 'grant'
    let reads = 0
    const { wrapper, callSpy } = await mountInspector(baseHandler({
      'access.assignments.preview': () => ({
        change, ifMatch: ASSIGNMENT_TAG, assignmentId: grant ? null : ASSIGNMENT_1,
      }),
      'access.explain': () => {
        if (++reads === 1) throw new Error('offline')
        return { allowed: true, deny_reason: null, trace: fullTrace() }
      },
    }))
    await openAndSelect(wrapper, { user: USER_BORIS, role: ROLE_OBSERVER, object: DEPT_SALES })
    await findButton(wrapper, grant ? 'Проверить выдачу' : 'Проверить отзыв')!.trigger('click')
    await flushPromises()
    await findButton(wrapper, grant ? 'Назначить роль' : 'Отозвать роль')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain(grant ? 'Роль назначена.' : 'Роль отозвана.')
    await findButton(wrapper, 'Повторить')!.trigger('click')
    await flushPromises()
    expect(callSpy.mock.calls.map(([op]) => op).filter((op) => op.startsWith('access.assignments.') || op === 'access.explain')).toEqual([
      'access.assignments.preview', grant ? 'access.assignments.store' : 'access.assignments.destroy',
      'access.explain', 'access.explain',
    ])
    expect(wrapper.emitted('changed')).toHaveLength(1)
    expect(wrapper.text()).toContain('Доступ разрешён')
  })

  it('handles 409 conflict with local retry and 422 validation error preserving selection', async () => {
    let previewAttempts = 0
    const { wrapper } = await mountInspector(
      baseHandler({
        'access.assignments.preview': () => {
          previewAttempts++
          if (previewAttempts === 1) throw makeError(409, 'conflict', 'ETag mismatch')
          if (previewAttempts === 2) {
            throw makeError(422, 'validation_error', 'Неверная роль', {
              roleId: ['Роль заархивирована.'],
            })
          }
          return {
            change: 'revoke',
            ifMatch: ASSIGNMENT_TAG,
            assignmentId: ASSIGNMENT_1,
            remaining: ['assignment'],
          }
        },
      }),
    )

    await openAndSelect(wrapper, { user: USER_BORIS, role: ROLE_OBSERVER, object: DEPT_SALES })
    await findButton(wrapper, 'Проверить отзыв')!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Назначение изменилось. Проверьте роль и обновите прогноз.')
    await findButton(wrapper, 'Повторить')!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Роль заархивирована.')
    expect((wrapper.find('select[aria-label="Сотрудник"]').element as HTMLSelectElement).value).toBe(USER_BORIS)

    await findButton(wrapper, 'Проверить отзыв')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Отзыв роли')
    expect(wrapper.text()).toContain('Есть ещё одно назначение этой роли.')
  })

  it('fails closed on 403 and emits revoked, and downgrades gracefully when departments read is forbidden', async () => {
    const { wrapper: deniedInit } = await mountInspector(
      baseHandler({
        'access.effective_permissions': () => {
          throw makeError(403, 'forbidden')
        },
      }),
    )
    await findButton(deniedInit, 'Проверить доступ')!.trigger('click')
    await flushPromises()
    expect(deniedInit.text()).toContain('Нет права на это действие.')
    expect(deniedInit.find('select[aria-label="Сотрудник"]').exists()).toBe(false)
    expect(deniedInit.emitted('revoked')).toHaveLength(1)

    const { wrapper: noCaps } = await mountInspector(
      baseHandler({
        'access.effective_permissions': () => perms({ 'org.member.view': { data_scope: 'company' } }),
      }),
    )
    await findButton(noCaps, 'Проверить доступ')!.trigger('click')
    await flushPromises()
    expect(noCaps.text()).toContain('Нет права на проверку или управление доступом.')
    expect(noCaps.emitted('revoked')).toHaveLength(1)

    const { wrapper: deptDenied } = await mountInspector(
      baseHandler({
        'org.departments.index': () => {
          throw makeError(403, 'forbidden')
        },
      }),
    )
    await openAndSelect(deptDenied)
    expect(deptDenied.find('select[aria-label="Действие"]').exists()).toBe(false)
    expect(deptDenied.emitted('revoked')).toBeUndefined()
  })

  it('closes access on an ordinary 403 during a revoke preview', async () => {
    const { wrapper } = await mountInspector(baseHandler({
      'access.assignments.preview': () => { throw makeError(403, 'forbidden') },
    }))
    await openAndSelect(wrapper, { user: USER_ANNA, role: ROLE_ADMIN })
    await findButton(wrapper, 'Проверить отзыв')!.trigger('click')
    await flushPromises()
    expect(wrapper.emitted('revoked')).toHaveLength(1)
    expect(wrapper.find('.matrix-panel').exists()).toBe(false)
    expect(findButton(wrapper, 'Проверить отзыв')).toBeUndefined()
  })

  it.each(['preview', 'destroy'])('handles last owner protection on 403 during %s without revoking access', async (phase) => {
    const lockout = makeError(403, 'lockout_prevented_last_company_owner')
    const { wrapper } = await mountInspector(
      baseHandler({
        'access.assignments.preview': () => {
          if (phase === 'preview') throw lockout
          return { change: 'revoke', ifMatch: ASSIGNMENT_TAG, assignmentId: ASSIGNMENT_1, remaining: [] }
        },
        'access.assignments.destroy': () => {
          throw lockout
        },
      }),
    )

    await openAndSelect(wrapper, { user: USER_ANNA, role: ROLE_ADMIN, object: DEPT_SALES })
    await findButton(wrapper, 'Проверить отзыв')!.trigger('click')
    await flushPromises()
    if (phase === 'destroy') {
      await findButton(wrapper, 'Отозвать роль')!.trigger('click')
      await flushPromises()
    }

    expect(wrapper.text()).toContain('Нельзя снять роль последнего владельца компании.')
    expect(wrapper.emitted('revoked')).toBeUndefined()
    expect(wrapper.emitted('changed')).toBeUndefined()
    expect(findButton(wrapper, 'Отозвать роль')).toBeUndefined()
    expect(findButton(wrapper, 'Проверить отзыв')).toBeDefined()
  })

  it('isolates state and drops stale responses when queryScope changes', async () => {
    const session = useSessionStore()
    let resolveExplain!: (value: unknown) => void
    const { wrapper } = await mountInspector(
      baseHandler({
        'access.explain': () =>
          new Promise((resolve) => {
            resolveExplain = resolve
          }),
      }),
    )

    await openAndSelect(wrapper, { user: USER_BORIS, role: ROLE_OBSERVER, object: DEPT_SALES })
    await findButton(wrapper, 'Проверить право')!.trigger('click')

    session.activeCompanyId = COMPANY_B
    session.invalidateContext()
    await nextTick()
    resolveExplain({
      allowed: true,
      deny_reason: null,
      scope: 'company',
      origin: 'manual',
      expires_at: null,
      trace: fullTrace(),
    })
    await flushPromises()

    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Доступ разрешён')
  })

  it('renders role matrix, filters by role and fails closed when AccessInspector emits revoked', async () => {
    const queryClient = new QueryClient({ defaultOptions: { queries: { retry: false } } })
    const workspace: Workspace = {
      actor: USER_ANNA,
      company: COMPANY_A,
      all_projects: true,
      chat_write: true,
      disk_write: true,
      task_submit: true,
      permissions: ['access.assignments.manage', 'org.users.manage'],
      users: [
        { id: USER_ANNA, name: 'Анна Админ' },
        { id: USER_BORIS, name: 'Борис Петров' },
      ],
      departments: [{ id: DEPT_SALES, name: 'Продажи', parent_id: null, members: [USER_ANNA, USER_BORIS] }],
      projects: [],
      roles: [
        { id: ROLE_ADMIN, code: 'company_owner', name: 'Владелец' },
        { id: ROLE_OBSERVER, code: 'observer', name: 'Наблюдатель' },
      ],
      assignments: [
        {
          id: ASSIGNMENT_1,
          user_id: USER_ANNA,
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
          user_id: USER_BORIS,
          role_id: ROLE_OBSERVER,
          code: 'observer',
          name: 'Наблюдатель',
          is_default: true,
          all_projects: false,
          chat_write: true,
          task_submit: false,
          disk_write: false,
        },
      ],
      tasks: [],
      total: 0,
      size: 25,
    }
    setApiRuntime({
      api: {
        workspace: vi.fn(async () => workspace),
        call: vi.fn(async (op: CellOperation) => {
          if (op === 'access.effective_permissions') throw makeError(403, 'forbidden')
          return {}
        }),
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
          FxSearchInput: true,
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

    expect(wrapper.text()).toContain('Матрица прав по ролям')
    await wrapper.find('select[aria-label="Фильтр по роли"]').setValue(ROLE_OBSERVER)
    await flushPromises()
    expect(wrapper.text()).not.toContain('Анна Админ')
    expect(wrapper.text()).toContain('Борис Петров')

    // Opening inspector and hitting 403 propagates fail-closed to TeamAccess
    await findButton(wrapper, 'Проверить доступ')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Нет доступа в текущей рабочей области.')
    expect(wrapper.text()).not.toContain('Борис Петров')
  })
})
