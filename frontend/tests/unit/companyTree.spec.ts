import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '~/core/contracts/problem.contracts'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import type { CellOperation, CellResult } from '~/core/api/cellTransport'
import { useSessionStore } from '~/stores/session.store'

vi.mock('~/components/ui/FxSheet.vue', async () => {
  const { defineComponent, h } = await import('vue')
  return {
    default: defineComponent({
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
            ? h('div', { role: 'dialog', 'aria-label': props.title, class: 'fx-sheet-stub' }, [
                h('h2', props.title),
                h(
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
              const val = (event.target as HTMLSelectElement).value
              emit('update:value', val || null)
            },
          },
          [
            h('option', { value: '' }, props.placeholder || '—'),
            ...(props.options as Array<{ label: string; value: string }>).map((opt) =>
              h('option', { value: opt.value }, opt.label),
            ),
          ],
        )
    },
  })
  return { ...actual, FxSelect: FakeSelect }
})

import CompanyTree from '~/features/organization/CompanyTree.vue'

const ACCOUNT_A = '01950000-0000-7000-8000-00000000aa01'
const ACCOUNT_B = '01950000-0000-7000-8000-00000000bb02'
const COMPANY_A = '01950000-0000-7000-8000-00000000ca01'
const COMPANY_B = '01950000-0000-7000-8000-00000000cb02'
const ROLE_ADMIN = '01950000-0000-7000-8000-00000000ra01'
const ROLE_READER = '01950000-0000-7000-8000-00000000rb01'

const DEPT_ROOT = '01950000-0000-7000-8000-00000000d001'
const DEPT_CHILD = '01950000-0000-7000-8000-00000000d002'
const DEPT_GRANDCHILD = '01950000-0000-7000-8000-00000000d003'
const DEPT_OTHER = '01950000-0000-7000-8000-00000000d004'
const DEPT_NO_HEAD = '01950000-0000-7000-8000-00000000d005'
const DEPT_NEW = '01950000-0000-7000-8000-00000000d006'
const PROJECT_1 = '01950000-0000-7000-8000-00000000f001'

const USER_1 = '01950000-0000-7000-8000-00000000e001'
const USER_2 = '01950000-0000-7000-8000-00000000e002'
const USER_3 = '01950000-0000-7000-8000-00000000e003'

const ETAG_V1 = '"v1-aabbccdd"'
const ETAG_V2 = '"v2-11223344"'
const PREVIEW_REF = 'a'.repeat(64)

function emptyMeta() {
  return { next_cursor: null, prev_cursor: null, has_more: false, limit: 25 }
}

function makeError(status: number, errorCode: string, message = `HTTP ${status}`) {
  return new ApiError({
    type: 'about:blank',
    title: errorCode,
    status,
    detail: message,
    error_code: errorCode,
  })
}

function deferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

type CallHandler = (
  operation: CellOperation,
  input: unknown,
  context: Record<string, unknown>,
  signal?: AbortSignal,
) => Promise<unknown>

const ALL_PERMS: NonNullable<CellResult<'org.departments.index'>['permissions']> = [
  'org.department.create',
  'org.department.edit',
  'org.department.delete',
]

function makeBaseHandler(overrides?: Partial<Record<CellOperation, CallHandler>>): CallHandler {
  const departments = [
    {
      id: DEPT_ROOT,
      name: 'Продажи',
      parent_id: null,
      path_ltree: 'root',
      head_user_id: USER_1,
      hasChildren: true,
      version: 1,
    },
    {
      id: DEPT_OTHER,
      name: 'Финансы',
      parent_id: null,
      path_ltree: 'fin',
      head_user_id: null,
      hasChildren: false,
      version: 1,
    },
  ]

  const childMap: Record<string, CellResult<'org.departments.index'>['data']> = {
    [DEPT_ROOT]: [
      {
        id: DEPT_CHILD,
        name: 'B2B',
        parent_id: DEPT_ROOT,
        path_ltree: 'root.b2b',
        head_user_id: USER_2,
        hasChildren: true,
        version: 1,
      },
    ],
    [DEPT_CHILD]: [
      {
        id: DEPT_GRANDCHILD,
        name: 'Ключевые клиенты',
        parent_id: DEPT_CHILD,
        path_ltree: 'root.b2b.key',
        head_user_id: null,
        hasChildren: false,
        version: 1,
      },
    ],
  }

  const allNodes = [...departments, ...childMap[DEPT_ROOT]!, ...childMap[DEPT_CHILD]!]

  const defaults: Partial<Record<CellOperation, CallHandler>> = {
    'org.departments.index': async (op, raw) => {
      const input = (raw ?? {}) as { parentId?: string | null; q?: string }
      if (input.q) {
        const needle = input.q.toLowerCase()
        return {
          data: allNodes.filter((n) => n.name?.toLowerCase().includes(needle)),
          permissions: ALL_PERMS,
          meta: emptyMeta(),
        }
      }
      if (input.parentId) {
        return {
          data: childMap[input.parentId] ?? [],
          permissions: ALL_PERMS,
          meta: emptyMeta(),
        }
      }
      return {
        data: input.parentId === null ? departments : allNodes,
        permissions: ALL_PERMS,
        meta: emptyMeta(),
      }
    },
    'org.departments.show': async (_op, raw) => {
      const { id } = raw as { id: string }
      const node = allNodes.find((n) => n.id === id)
      if (!node) throw makeError(404, 'not_found')
      return { ...node, etag: ETAG_V1 }
    },
    'org.departments.leadership': async (_op, raw) => {
      const { id } = raw as { id: string }
      if (id === DEPT_OTHER || id === DEPT_NO_HEAD) {
        return { head: null, deputies: { data: [], meta: emptyMeta() } }
      }
      return {
        head: { id: USER_1, full_name: 'Анна Руководитель' },
        deputies: { data: [{ id: USER_2, full_name: 'Борис Зам' }], meta: emptyMeta() },
      }
    },
    'org.users.index': async (_op, raw) => {
      const input = (raw ?? {}) as { departmentId?: string; q?: string }
      const allUsers = [
        {
          id: USER_2,
          full_name: 'Борис Зам',
          status: 'active',
          member_role: 'deputy' as const,
          is_primary: true,
        },
        {
          id: USER_3,
          full_name: 'Вера Совместитель',
          status: 'active',
          member_role: 'member' as const,
          is_primary: false,
        },
      ]
      if (input.q) {
        const needle = input.q.toLowerCase()
        return {
          data: allUsers.filter((u) => u.full_name.toLowerCase().includes(needle)),
          meta: emptyMeta(),
        }
      }
      return { data: allUsers, meta: emptyMeta() }
    },
    'org.departments.store': async (_op, raw) => {
      const body = raw as { name: string; parent_id: string | null; head_user_id?: string | null }
      return {
        id: DEPT_NEW,
        name: body.name,
        parent_id: body.parent_id,
        head_user_id: body.head_user_id ?? null,
        version: 1,
        etag: ETAG_V1,
      }
    },
    'org.departments.update': async (_op, raw) => {
      const body = raw as { id: string; name?: string; parent_id?: string | null; status?: 'closed' }
      return {
        id: body.id,
        name: body.name ?? 'Продажи',
        parent_id: body.parent_id ?? null,
        status: body.status,
        version: 2,
        etag: ETAG_V2,
        orgEpoch: 2,
        operationId: '01950000-0000-7000-8000-000000000999',
      }
    },
    'org.departments.change_preview': async () => ({
      previewRef: PREVIEW_REF,
      expectedOrgEpoch: 1,
      impact: {
        departmentCount: 2,
        memberCount: 3,
        affectedProjectCount: 1,
        affectedProjectIds: [PROJECT_1],
        unassignedTaskCount: 0,
        lostPermissions: ['projects.project.view' as const],
      },
    }),
  }

  return async (operation, input, context, signal) => {
    const fn = overrides?.[operation] ?? defaults[operation]
    if (!fn) throw new Error(`Unhandled operation: ${operation}`)
    return fn(operation, input, context, signal)
  }
}

async function mountTree(
  handler: CallHandler,
  options: {
    picking?: boolean
    scope?: { accountId?: string; companyId?: string; roleId?: string }
  } = {},
) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.activeAccountId = options.scope?.accountId ?? ACCOUNT_A
  session.activeCompanyId = options.scope?.companyId ?? COMPANY_A
  session.activeRoleId = options.scope?.roleId ?? ROLE_ADMIN
  session.contextEpoch++

  const callSpy = vi.fn(handler)
  setApiRuntime({
    api: { call: callSpy } as never,
    config: DEFAULT_RUNTIME_CONFIG,
  })

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: defineComponent({ render: () => h('div') }) }],
  })
  await router.push('/admin/organization')

  const wrapper = mount(CompanyTree, {
    props: { picking: options.picking },
    attachTo: document.body,
    global: {
      plugins: [pinia, router, vaporInteropPlugin],
    },
  })
  await flushPromises()
  return { wrapper, session, callSpy }
}

function findButton(wrapper: ReturnType<typeof mount>, text: string) {
  return wrapper.findAll('button').find((b) => b.text().trim() === text)
}

describe('CompanyTree (UI-36)', () => {
  beforeEach(() => {
    vi.useFakeTimers()
  })

  afterEach(() => {
    vi.useRealTimers()
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('renders root departments, flags departments without head, and lazily expands children', async () => {
    const { wrapper, callSpy } = await mountTree(makeBaseHandler())

    expect(wrapper.text()).toContain('Структура компании')
    expect(wrapper.text()).toContain('Продажи')
    expect(wrapper.text()).toContain('Финансы')
    expect(wrapper.text()).toContain('Без руководителя')
    expect(wrapper.text()).not.toContain('B2B')

    const expandBtn = wrapper.find('button[aria-label="Раскрыть: Продажи"]')
    expect(expandBtn.exists()).toBe(true)
    await expandBtn.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('B2B')
    expect(callSpy).toHaveBeenCalledWith(
      'org.departments.index',
      { parentId: DEPT_ROOT, cursor: undefined },
      expect.objectContaining({ companyId: COMPANY_A, activeRoleId: ROLE_ADMIN }),
      expect.any(AbortSignal),
    )

    // Collapse hides child
    await wrapper.find('button[aria-label="Свернуть: Продажи"]').trigger('click')
    await nextTick()
    expect(wrapper.text()).not.toContain('B2B')
  })

  it('inspects department with leadership, multiple assignments, and department without head', async () => {
    const { wrapper } = await mountTree(makeBaseHandler())

    await findButton(wrapper, 'Продажи')!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Анна Руководитель')
    expect(wrapper.text()).toContain('Борис Зам')
    expect(wrapper.text()).toContain('Основной отдел')
    expect(wrapper.text()).toContain('Заместитель')
    expect(wrapper.text()).toContain('Вера Совместитель')
    expect(wrapper.text()).toContain('По совместительству')

    // Department without head
    await findButton(wrapper, 'Финансы')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Не назначен')
  })

  it('discards leadership on a forbidden next page and restarts at the first page after recovery', async () => {
    const cursors: Array<string | undefined> = []
    const { wrapper } = await mountTree(makeBaseHandler({
      'org.departments.leadership': async (_op, input) => {
        const { cursor } = input as { cursor?: string }
        cursors.push(cursor)
        if (cursor) throw makeError(403, 'forbidden')
        return {
          head: { id: USER_1, full_name: 'Начальник отдела' },
          deputies: {
            data: [{ id: USER_3, full_name: cursors.length === 1 ? 'Прежний заместитель' : 'Новый заместитель' }],
            meta: { ...emptyMeta(), next_cursor: 'more' },
          },
        }
      },
    }))
    await findButton(wrapper, 'Продажи')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Прежний заместитель')
    await findButton(wrapper, 'Показать ещё заместителей')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Нет доступа')
    expect(wrapper.text()).not.toContain('Начальник отдела')
    expect(wrapper.text()).not.toContain('Прежний заместитель')
    expect(findButton(wrapper, 'Показать ещё заместителей')).toBeUndefined()

    await findButton(wrapper, 'Повторить')!.trigger('click')
    await flushPromises()
    await findButton(wrapper, 'Продажи')!.trigger('click')
    await flushPromises()
    expect(cursors).toEqual([undefined, 'more', undefined])
    expect(wrapper.text()).toContain('Новый заместитель')
    expect(wrapper.text()).not.toContain('Прежний заместитель')
  })

  it('navigates to parent department via back button', async () => {
    const { wrapper } = await mountTree(makeBaseHandler())

    await wrapper.find('button[aria-label="Раскрыть: Продажи"]').trigger('click')
    await flushPromises()
    await findButton(wrapper, 'B2B')!.trigger('click')
    await flushPromises()

    const backBtn = findButton(wrapper, 'Продажи')
    expect(backBtn).toBeDefined()
    await wrapper.find('.back-parent').trigger('click')
    await flushPromises()
    expect(wrapper.find('h2').text()).toBe('Продажи')
  })

  it('searches departments and people, shows empty state and resets search', async () => {
    const { wrapper } = await mountTree(makeBaseHandler())

    const input = wrapper.find('#company-tree-search input')
    await input.setValue('Вера')
    vi.advanceTimersByTime(300)
    await flushPromises()

    expect(wrapper.text()).toContain('Отделы не найдены.')
    expect(wrapper.text()).toContain('Вера Совместитель')

    const resetBtn = findButton(wrapper, 'Сбросить поиск')
    expect(resetBtn).toBeDefined()
    await resetBtn!.trigger('click')
    vi.advanceTimersByTime(300)
    await flushPromises()

    expect(wrapper.text()).toContain('Продажи')
    expect(wrapper.text()).toContain('Финансы')
  })

  it('switches between tree, chart (with zoom), and teams (honest API limitation)', async () => {
    const { wrapper } = await mountTree(makeBaseHandler())

    // Chart view
    await findButton(wrapper, 'Схема')!.trigger('click')
    await nextTick()
    expect(wrapper.text()).toContain('Масштаб: 100%')
    await wrapper.find('button[aria-label="Увеличить масштаб"]').trigger('click')
    expect(wrapper.text()).toContain('Масштаб: 110%')
    await wrapper.find('button[aria-label="Сбросить масштаб"]').trigger('click')
    expect(wrapper.text()).toContain('Масштаб: 100%')

    // Teams view shows honest limitation
    await findButton(wrapper, 'Команды')!.trigger('click')
    await nextTick()
    expect(wrapper.text()).toContain('org.teams.*')
    expect(wrapper.text()).toContain('не реализован')
    expect(findButton(wrapper, 'Подобрать команду')).toBeDefined()
  })

  it('creates a department and retries with the same idempotency key after 500', async () => {
    let attempts = 0
    const keys: string[] = []
    const handler = makeBaseHandler({
      'org.departments.store': async (_op, raw, ctx) => {
        attempts++
        keys.push(String(ctx.idempotencyKey))
        if (attempts === 1) throw makeError(503, 'upstream_unavailable')
        const body = raw as { name: string; parent_id: string | null }
        return {
          id: DEPT_NEW,
          name: body.name,
          parent_id: body.parent_id,
          head_user_id: null,
          version: 1,
          etag: ETAG_V1,
        }
      },
    })
    const { wrapper } = await mountTree(handler)

    await findButton(wrapper, 'Новый отдел')!.trigger('click')
    await flushPromises()

    const nameInput = wrapper.find('[role="dialog"] input[aria-label="Название отдела"]')
    await nameInput.setValue('Маркетинг')

    await findButton(wrapper, 'Создать отдел')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Не удалось подтвердить результат. Повторите ту же команду.')

    // Retry with same idempotency key
    await findButton(wrapper, 'Создать отдел')!.trigger('click')
    await flushPromises()

    expect(attempts).toBe(2)
    expect(keys[0]).toBeTruthy()
    expect(keys[1]).toBe(keys[0])
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Отдел создан.')
  })

  it('renames a department using If-Match without requiring change preview', async () => {
    const updateSpy = vi.fn(async (_op, raw) => {
      const body = raw as { id: string; name: string }
      return { id: body.id, name: body.name, version: 2, etag: ETAG_V2 }
    })
    const previewSpy = vi.fn()
    const { wrapper } = await mountTree(
      makeBaseHandler({
        'org.departments.update': updateSpy,
        'org.departments.change_preview': previewSpy,
      }),
    )

    await findButton(wrapper, 'Продажи')!.trigger('click')
    await flushPromises()

    await findButton(wrapper, 'Переименовать отдел')!.trigger('click')
    await nextTick()

    const nameInput = wrapper.find('[role="dialog"] input[aria-label="Название отдела"]')
    expect((nameInput.element as HTMLInputElement).value).toBe('Продажи')
    // Save disabled until changed
    expect(findButton(wrapper, 'Сохранить название')!.attributes('disabled')).toBeDefined()

    await nameInput.setValue('Коммерция')
    await nextTick()
    await findButton(wrapper, 'Сохранить название')!.trigger('click')
    await flushPromises()

    expect(previewSpy).not.toHaveBeenCalled()
    expect(updateSpy).toHaveBeenCalledWith(
      'org.departments.update',
      { id: DEPT_ROOT, name: 'Коммерция' },
      expect.objectContaining({ ifMatch: ETAG_V1, idempotencyKey: expect.any(String) }),
      expect.any(AbortSignal),
    )
    expect(wrapper.text()).toContain('Отдел переименован.')
  })

  it('blocks descendants by parent_id in a collapsed branch without path_ltree', async () => {
    const root = { id: DEPT_ROOT, name: 'Продажи', parent_id: null, version: 1, hasChildren: true }
    const other = { id: DEPT_OTHER, name: 'Финансы', parent_id: null }
    const { wrapper } = await mountTree(makeBaseHandler({
      'org.departments.index': async (_op, input) => ({
        data: (input as { parentId?: string | null }).parentId === null ? [root, other] : [
          { id: DEPT_GRANDCHILD, name: 'Клиенты', parent_id: DEPT_CHILD },
          { id: DEPT_CHILD, name: 'B2B', parent_id: DEPT_ROOT },
          root, other,
        ],
        permissions: ALL_PERMS, meta: emptyMeta(),
      }),
      'org.departments.show': async () => ({ ...root, etag: ETAG_V1 }),
    }))
    await findButton(wrapper, 'Продажи')!.trigger('click')
    await flushPromises()
    await findButton(wrapper, 'Переместить отдел')!.trigger('click')
    await flushPromises()
    const options = wrapper.get('select[aria-label="Целевой отдел"]').findAll('option')
    expect(options.map((option) => option.attributes('value')).filter(Boolean)).toEqual([DEPT_OTHER])
  })

  it('prevents cycles in move destinations and previews impact before confirming move', async () => {
    const { wrapper, callSpy } = await mountTree(makeBaseHandler())

    // Expand tree so branches are loaded too
    await wrapper.find('button[aria-label="Раскрыть: Продажи"]').trigger('click')
    await flushPromises()
    await findButton(wrapper, 'Продажи')!.trigger('click')
    await flushPromises()

    await findButton(wrapper, 'Переместить отдел')!.trigger('click')
    await flushPromises()

    const select = wrapper.find('[role="dialog"] select[aria-label="Целевой отдел"]')
    const optionValues = select.findAll('option').map((o) => o.attributes('value'))
    // Self and descendants (via branches and path_ltree) are blocked
    expect(optionValues).not.toContain(DEPT_ROOT)
    expect(optionValues).not.toContain(DEPT_CHILD)
    expect(optionValues).not.toContain(DEPT_GRANDCHILD)
    expect(optionValues).toContain(DEPT_OTHER)

    await select.setValue(DEPT_OTHER)
    await nextTick()

    await findButton(wrapper, 'Предпросмотр последствий')!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('Последствия изменения')
    expect(wrapper.text()).toContain('Чтение проектов')
    expect(wrapper.text()).toContain(PROJECT_1)

    await findButton(wrapper, 'Подтвердить изменение')!.trigger('click')
    await flushPromises()

    expect(callSpy).toHaveBeenCalledWith(
      'org.departments.update',
      expect.objectContaining({
        id: DEPT_ROOT,
        parent_id: DEPT_OTHER,
        previewRef: PREVIEW_REF,
        expectedOrgEpoch: 1,
      }),
      expect.objectContaining({ ifMatch: ETAG_V1 }),
      expect.any(AbortSignal),
    )
    expect(wrapper.text()).toContain('Отдел перемещён.')
  })

  it('closes a non-empty department after previewing impact', async () => {
    const { wrapper, callSpy } = await mountTree(makeBaseHandler())

    await findButton(wrapper, 'Продажи')!.trigger('click')
    await flushPromises()

    await findButton(wrapper, 'Закрыть отдел')!.trigger('click')
    await flushPromises()

    await findButton(wrapper, 'Предпросмотр последствий')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Последствия изменения')

    await findButton(wrapper, 'Подтвердить изменение')!.trigger('click')
    await flushPromises()

    expect(callSpy).toHaveBeenCalledWith(
      'org.departments.update',
      expect.objectContaining({
        id: DEPT_ROOT,
        status: 'closed',
        previewRef: PREVIEW_REF,
        expectedOrgEpoch: 1,
      }),
      expect.objectContaining({ ifMatch: ETAG_V1 }),
      expect.any(AbortSignal),
    )
    expect(wrapper.text()).toContain('Отдел закрыт.')
  })

  it('shows error with local retry for root load and department inspect', async () => {
    let failRoot = true
    let failShow = true
    const { wrapper } = await mountTree(
      makeBaseHandler({
        'org.departments.index': async (_op, raw) => {
          if (failRoot) throw makeError(500, 'server_error', 'Сбой загрузки отделов')
          const input = (raw ?? {}) as { parentId?: string | null }
          if (input.parentId) return { data: [], permissions: ALL_PERMS, meta: emptyMeta() }
          return {
            data: [{ id: DEPT_ROOT, name: 'Продажи', parent_id: null, head_user_id: USER_1, hasChildren: false, version: 1 }],
            permissions: ALL_PERMS,
            meta: emptyMeta(),
          }
        },
        'org.departments.show': async () => {
          if (failShow) throw makeError(500, 'server_error', 'Сбой карточки отдела')
          return { id: DEPT_ROOT, name: 'Продажи', parent_id: null, version: 1, etag: ETAG_V1 }
        },
      }),
    )

    expect(wrapper.text()).toContain('Сбой загрузки отделов')
    failRoot = false
    await findButton(wrapper, 'Повторить')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Продажи')

    await findButton(wrapper, 'Продажи')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Сбой карточки отдела')

    failShow = false
    const retryButtons = wrapper.findAll('button').filter((b) => b.text().trim() === 'Повторить')
    await retryButtons[retryButtons.length - 1]!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Анна Руководитель')
  })

  it('fails closed on 403 from root load, search, inspect, and mutation', async () => {
    let mode: 'ok' | '403-search' | '403-show' | '403-store' = 'ok'
    const handler = makeBaseHandler({
      'org.departments.index': async (op, raw, ctx, signal) => {
        const input = (raw ?? {}) as { q?: string }
        if (mode === '403-search' && input.q) throw makeError(403, 'forbidden')
        return makeBaseHandler()(op, raw, ctx, signal)
      },
      'org.departments.show': async (op, raw, ctx, signal) => {
        if (mode === '403-show') throw makeError(403, 'forbidden')
        return makeBaseHandler()(op, raw, ctx, signal)
      },
      'org.departments.store': async () => {
        if (mode === '403-store') throw makeError(403, 'forbidden')
        return { id: DEPT_NEW, name: 'X', parent_id: null, version: 1, etag: ETAG_V1 }
      },
    })

    const { wrapper } = await mountTree(handler)
    expect(wrapper.text()).toContain('Продажи')
    expect(findButton(wrapper, 'Новый отдел')).toBeDefined()

    // 403 on inspect clears selection and hides actions
    mode = '403-show'
    await findButton(wrapper, 'Продажи')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Нет доступа в текущей рабочей области.')
    expect(findButton(wrapper, 'Переименовать отдел')).toBeUndefined()
    expect(findButton(wrapper, 'Переместить отдел')).toBeUndefined()

    // 403 on search wipes previously visible tree and rights
    mode = '403-search'
    await wrapper.find('#company-tree-search input').setValue('секрет')
    vi.advanceTimersByTime(300)
    await flushPromises()
    expect(wrapper.text()).toContain('Нет доступа в текущей рабочей области.')
    expect(wrapper.text()).not.toContain('Продажи')
    expect(findButton(wrapper, 'Новый отдел')).toBeUndefined()
    expect(findButton(wrapper, 'Подобрать команду')).toBeUndefined()
    expect(wrapper.find('[role="tablist"]').exists()).toBe(false)
    expect(findButton(wrapper, 'Повторить')).toBeDefined()

    // Recover, then 403 on mutation fails closed and closes dialog
    mode = '403-store'
    await findButton(wrapper, 'Повторить')!.trigger('click')
    await flushPromises()
    await findButton(wrapper, 'Новый отдел')!.trigger('click')
    await flushPromises()
    await wrapper.find('[role="dialog"] input[aria-label="Название отдела"]').setValue('Новый')
    await findButton(wrapper, 'Создать отдел')!.trigger('click')
    await flushPromises()
    expect(wrapper.find('[role="dialog"]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Продажи')
    expect(findButton(wrapper, 'Новый отдел')).toBeUndefined()
  })

  it('isolates state by queryScope and discards late responses from previous scope', async () => {
    const staleDetail = deferred<CellResult<'org.departments.show'>>()
    const calls: string[] = []
    const handler = makeBaseHandler({
      'org.departments.index': async (_op, _raw, ctx) => {
        const companyId = String(ctx.companyId)
        calls.push(`index:${companyId}`)
        return {
          data: [
            {
              id: companyId === COMPANY_A ? DEPT_ROOT : DEPT_OTHER,
              name: companyId === COMPANY_A ? 'Отдел Альфа' : 'Отдел Бета',
              parent_id: null,
              head_user_id: USER_1,
              hasChildren: false,
              version: 1,
            },
          ],
          permissions: ALL_PERMS,
          meta: emptyMeta(),
        }
      },
      'org.departments.show': async () => staleDetail.promise,
    })

    const { wrapper, session } = await mountTree(handler)
    expect(wrapper.text()).toContain('Отдел Альфа')

    // Start slow inspect in COMPANY_A
    await findButton(wrapper, 'Отдел Альфа')!.trigger('click')
    await nextTick()

    // Switch scope to ACCOUNT_B / COMPANY_B / ROLE_READER
    session.activeAccountId = ACCOUNT_B
    session.activeCompanyId = COMPANY_B
    session.activeRoleId = ROLE_READER
    session.contextEpoch++
    await flushPromises()

    expect(wrapper.text()).not.toContain('Отдел Альфа')
    expect(wrapper.text()).toContain('Отдел Бета')
    expect(calls).toContain(`index:${COMPANY_B}`)

    // Late response from COMPANY_A resolves — must be ignored!
    staleDetail.resolve({
      id: DEPT_ROOT,
      name: 'УТЕЧКА Альфа',
      parent_id: null,
      version: 1,
      etag: ETAG_V1,
    })
    await flushPromises()
    expect(wrapper.text()).not.toContain('УТЕЧКА Альфа')
    expect(wrapper.text()).toContain('Отдел Бета')
  })

  it('supports picking mode and emits confirmed selection', async () => {
    const { wrapper } = await mountTree(makeBaseHandler(), { picking: true })

    expect(wrapper.find('[role="tablist"]').exists()).toBe(false)
    expect(findButton(wrapper, 'Новый отдел')).toBeUndefined()

    const confirmBtn = findButton(wrapper, 'Подтвердить выбор')!
    expect(confirmBtn.attributes('disabled')).toBeDefined()

    const checkbox = wrapper.find('input[type="checkbox"]')
    if (checkbox.exists()) {
      await checkbox.setValue(true)
    } else {
      await wrapper.find('[aria-label="Выбрать отдел Продажи"]').trigger('click')
    }
    await nextTick()

    await confirmBtn.trigger('click')
    const emitted = wrapper.emitted('confirmed')
    expect(emitted).toBeTruthy()
    expect(emitted![0]![0]).toEqual({ departmentIds: [DEPT_ROOT], employeeIds: [] })
  })

  it('retries failed branch expansion and failed drawer options loading', async () => {
    let failBranch = true
    let failOptions = true
    const base = makeBaseHandler()
    const { wrapper } = await mountTree(async (op, raw, ctx, signal) => {
      if (op === 'org.departments.index') {
        const input = (raw ?? {}) as { parentId?: string | null; q?: string }
        if (input.parentId === DEPT_ROOT && failBranch) {
          throw makeError(500, 'branch_fail', 'Сбой загрузки подотделов')
        }
        if (input.parentId === undefined && failOptions) {
          throw makeError(500, 'options_fail', 'Сбой списка отделов')
        }
      }
      return base(op, raw, ctx, signal)
    })

    // Branch expand fails, retry succeeds
    await wrapper.find('button[aria-label="Раскрыть: Продажи"]').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Сбой загрузки подотделов')
    failBranch = false
    await findButton(wrapper, 'Повторить')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('B2B')

    // Drawer options load fails, retry succeeds
    await findButton(wrapper, 'Новый отдел')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Сбой списка отделов')
    failOptions = false
    await findButton(wrapper, 'Повторить загрузку')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).not.toContain('Сбой списка отделов')
  })

  it('fails closed immediately on initial 403', async () => {
    const { wrapper } = await mountTree(
      makeBaseHandler({
        'org.departments.index': async () => {
          throw makeError(403, 'forbidden')
        },
      }),
    )

    expect(wrapper.text()).toContain('Нет доступа в текущей рабочей области.')
    expect(wrapper.find('[role="tablist"]').exists()).toBe(false)
    expect(wrapper.find('#company-tree-search').exists()).toBe(false)
    expect(findButton(wrapper, 'Новый отдел')).toBeUndefined()
    expect(findButton(wrapper, 'Подобрать команду')).toBeUndefined()
    expect(findButton(wrapper, 'Повторить')).toBeDefined()
  })
})
