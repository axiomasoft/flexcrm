import { flushPromises, mount } from '@vue/test-utils'
import { NConfigProvider } from 'naive-ui'
import { createPinia, setActivePinia } from 'pinia'
import * as v from 'valibot'
import { defineComponent, h, nextTick, ref, vaporInteropPlugin } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { ApiError } from '~/core/contracts/problem.contracts'
import { draftKey } from '~/core/drafts/storage'
import { useSessionStore } from '~/stores/session.store'
import ProjectWizard from '~/features/projects/ProjectWizard.vue'
import {
  buildProjectCreatePayload,
  createEmptyProjectDraft,
  formatProjectCreateError,
  isEmptyProjectDraft,
  parseProjectTags,
  ProjectDraftSchema,
  validateProjectStep0,
  validateProjectStep1,
} from '~/features/projects/projectWizard'

const mockCall = vi.fn()

vi.mock('~/core/api/clientSingleton', async (importOriginal) => {
  const actual = await importOriginal<typeof import('~/core/api/clientSingleton')>()
  return {
    ...actual,
    getApiClient: () => ({ call: mockCall }),
  }
})

const ACTOR_ID = '01941234-aaaa-7000-8000-000000000001'
const MOD_ID = '01941234-aaaa-7000-8000-000000000002'
const MEMBER_ID = '01941234-aaaa-7000-8000-000000000003'
const GUEST_ID = '01941234-aaaa-7000-8000-000000000004'
const OWNER_ID = '01941234-aaaa-7000-8000-000000000005'
const ACCOUNT_ID = '01941234-0000-7000-8000-000000000001'
const COMPANY_ID = '01941234-bbbb-7000-8000-000000000010'
const ROLE_ID = '01941234-0000-7000-8000-000000000002'
const PROJECT_ID = '01941234-cccc-7000-8000-000000000099'
const OP_ID = '01941234-dddd-7000-8000-000000000099'

const sampleUsers = [
  { id: ACTOR_ID, full_name: 'Марина Соколова', status: 'active' },
  { id: MOD_ID, full_name: 'Алексей Морозов', status: 'active' },
  { id: MEMBER_ID, full_name: 'Борис Волков', status: 'active' },
  { id: GUEST_ID, full_name: 'Елена Клиент', status: 'active' },
  { id: OWNER_ID, full_name: 'Игорь Руководитель', status: 'active' },
]

function getDraftStorageKey(owner = ACTOR_ID) {
  return draftKey(owner, [ACCOUNT_ID, COMPANY_ID, ROLE_ID], ['project', 'new'])
}

function seedDraft(overrides: Partial<ReturnType<typeof createEmptyProjectDraft>>) {
  const value = { ...createEmptyProjectDraft(), ...overrides }
  sessionStorage.setItem(
    getDraftStorageKey(),
    JSON.stringify({ value: JSON.stringify(value), expires: Date.now() + 60_000 }),
  )
}

function setupSession(options: { withIdentity?: boolean; companyId?: string } = {}) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.$patch({
    activeAccountId: ACCOUNT_ID,
    activeCompanyId: options.companyId ?? COMPANY_ID,
    activeRoleId: ROLE_ID,
    identity: options.withIdentity === false
      ? null
      : {
          id: ACTOR_ID,
          email: 'marina@test.local',
          fullName: 'Марина Соколова',
        },
  })
  return { pinia, session }
}

async function mountWizard(options: {
  show?: boolean
  withIdentity?: boolean
  companyId?: string
} = {}) {
  const { pinia, session } = setupSession(options)
  const show = ref(options.show ?? true)
  const createdIds: string[] = []
  let closed = 0

  const Root = defineComponent({
    setup() {
      return () => h(NConfigProvider, null, {
        default: () => h(ProjectWizard, {
          show: show.value,
          onClose: () => {
            closed++
            show.value = false
          },
          onCreated: (id: string) => {
            createdIds.push(id)
            show.value = false
          },
        }),
      })
    },
  })

  const wrapper = mount(Root, {
    attachTo: document.body,
    global: { plugins: [pinia, vaporInteropPlugin] },
  })
  await flushPromises()
  await nextTick()

  const body = () => document.body
  const findBtn = (label: string) =>
    Array.from(body().querySelectorAll('button')).find(
      (btn) => btn.textContent?.trim() === label,
    ) ?? null
  const clickBtn = async (label: string) => {
    const btn = findBtn(label)
    if (!btn) throw new Error(`Button not found: ${label}`)
    btn.click()
    await flushPromises()
    await nextTick()
  }
  const setInputByLabel = async (labelText: string, value: string) => {
    const label = Array.from(body().querySelectorAll('label')).find((el) =>
      el.textContent?.trim().startsWith(labelText),
    )
    const input = label?.querySelector<HTMLInputElement | HTMLTextAreaElement>('input, textarea')
    if (!input) throw new Error(`Input not found for label: ${labelText}`)
    input.value = value
    input.dispatchEvent(new Event('input', { bubbles: true }))
    input.dispatchEvent(new Event('change', { bubbles: true }))
    await nextTick()
    return input
  }

  return {
    wrapper,
    session,
    show,
    createdIds,
    get closed() { return closed },
    body,
    findBtn,
    clickBtn,
    setInputByLabel,
  }
}

function createMemoryStorage(): Storage {
  const data = new Map<string, string>()
  return {
    get length() { return data.size },
    clear: () => { data.clear() },
    getItem: (key: string) => data.get(key) ?? null,
    key: (index: number) => Array.from(data.keys())[index] ?? null,
    removeItem: (key: string) => { data.delete(key) },
    setItem: (key: string, value: string) => { data.set(key, String(value)) },
  }
}

beforeEach(() => {
  mockCall.mockReset()
  vi.stubGlobal('sessionStorage', createMemoryStorage())
  vi.stubGlobal('localStorage', createMemoryStorage())
  document.body.innerHTML = ''
  mockCall.mockImplementation(async (op: string) => {
    if (op === 'org.users.index') return { data: sampleUsers }
    if (op === 'projects.project.create') {
      return {
        data: {
          id: PROJECT_ID,
          version: 1,
          operation_id: OP_ID,
          provisioning_state: 'provisioning',
        },
      }
    }
    throw new Error(`Unexpected op: ${op}`)
  })
})

afterEach(() => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
  document.body.innerHTML = ''
})

describe('UI-11: projectWizard helpers', () => {
  it('validates step 0 fields accurately', () => {
    const empty = createEmptyProjectDraft()
    const errs = validateProjectStep0(empty)
    expect(errs.name).toBe('Укажите название проекта.')
    expect(errs.code).toBe('Укажите код проекта.')

    const invalid = {
      ...empty,
      name: '  ',
      code: '-BAD',
      goal: 'x'.repeat(501),
      description: 'y'.repeat(12001),
      startsOn: '2026-05-10',
      endsOn: '2026-05-01',
      tags: Array.from({ length: 21 }, (_, i) => `t${i}`).join(','),
    }
    const invalidErrs = validateProjectStep0(invalid)
    expect(invalidErrs.name).toBeTruthy()
    expect(invalidErrs.code).toBeTruthy()
    expect(invalidErrs.goal).toBeTruthy()
    expect(invalidErrs.description).toBeTruthy()
    expect(invalidErrs.dates).toBe('Дата завершения раньше начала проекта.')
    expect(invalidErrs.tags).toBe('Не более 20 тегов.')

    expect(
      validateProjectStep0({ ...empty, name: 'Филиал', code: 'BRANCH_01', tags: 'a, b, a' }),
    ).toEqual({})
    expect(parseProjectTags(' a, b, , a , c ')).toEqual(['a', 'b', 'c'])
  })

  it('validates step 1 owner, duplicates, and member limit', () => {
    const empty = createEmptyProjectDraft()
    expect(validateProjectStep1(empty, null).owner).toBeTruthy()
    expect(validateProjectStep1(empty, ACTOR_ID)).toEqual({})

    const crossRoleDup = {
      ...empty,
      owner: OWNER_ID,
      moderators: [MEMBER_ID],
      members: [MEMBER_ID],
      guests: [OWNER_ID],
    }
    const dupErrs = validateProjectStep1(crossRoleDup, ACTOR_ID)
    expect(dupErrs.members).toContain('уже указан')
    expect(dupErrs.guests).toContain('уже указан')

    const selfDup = {
      ...empty,
      members: [ACTOR_ID],
    }
    expect(validateProjectStep1(selfDup, ACTOR_ID).members).toBeTruthy()

    const tooMany = {
      ...empty,
      members: Array.from({ length: 101 }, (_, i) => `u-${i}`),
    }
    expect(validateProjectStep1(tooMany, ACTOR_ID).total).toBeTruthy()
  })

  it('builds project create payload with moderators, members, and guests', () => {
    const draft = {
      ...createEmptyProjectDraft(),
      name: '  Новый филиал  ',
      code: 'BRANCH-01',
      goal: '  Запуск  ',
      description: '   ',
      tags: 'crm, launch, crm',
      startsOn: '2026-01-10',
      endsOn: '2026-06-30',
      visibility: 'internal_company' as const,
      owner: OWNER_ID,
      moderators: [MOD_ID],
      members: [MEMBER_ID],
      guests: [GUEST_ID],
    }
    expect(buildProjectCreatePayload(draft)).toEqual({
      code: 'BRANCH-01',
      name: 'Новый филиал',
      description: null,
      goal: 'Запуск',
      startsOn: '2026-01-10',
      endsOn: '2026-06-30',
      visibility: 'internal_company',
      tags: ['crm', 'launch'],
      ownerId: OWNER_ID,
      switches: { tasks: true, drive: true, chat: true, feed: true, notifications: true },
      guestScope: 'assigned_or_followed_only',
      memberRefs: [
        { userId: MOD_ID, role: 'project_moderator' },
        { userId: MEMBER_ID, role: 'project_member' },
        { userId: GUEST_ID, role: 'external_guest' },
      ],
    })
  })

  it('maps 403/404/409/422 and network errors with proper pending policy', () => {
    expect(formatProjectCreateError(new ApiError({ status: 403, title: 'Forbidden' }))).toMatchObject({
      clearPending: true,
      targetStep: null,
    })
    expect(formatProjectCreateError(new ApiError({ status: 404, title: 'Not Found' }))).toMatchObject({
      clearPending: true,
      targetStep: 1,
    })
    expect(formatProjectCreateError(new ApiError({ status: 409, title: 'Conflict' }))).toMatchObject({
      clearPending: true,
      targetStep: 0,
    })
    const err422 = formatProjectCreateError(new ApiError({
      status: 422,
      title: 'Validation',
      errors: { code: ['invalid'] },
    }))
    expect(err422.clearPending).toBe(true)
    expect(err422.message).toContain('code')

    expect(formatProjectCreateError(new TypeError('Failed to fetch'))).toMatchObject({
      clearPending: false,
      targetStep: null,
    })
  })

  it('detects empty drafts and parses persisted schema', () => {
    const empty = createEmptyProjectDraft()
    expect(isEmptyProjectDraft(empty)).toBe(true)
    expect(isEmptyProjectDraft({ ...empty, name: 'Test' })).toBe(false)
    expect(isEmptyProjectDraft({ ...empty, moderators: [MOD_ID] })).toBe(false)
    expect(v.parse(ProjectDraftSchema, { ...empty, step: 2 })).toEqual({ ...empty, step: 2 })
  })
})

describe('UI-11: ProjectWizard component', () => {
  it('shows inline validation on step 0, cover preview, and blocks advancing when invalid', async () => {
    const ctx = await mountWizard()
    try {
      expect(ctx.body().textContent).toContain('Шаг 1 из 3 · Описание')
      expect(ctx.body().querySelector('[aria-label="Образец оформления проекта"]')).not.toBeNull()

      await ctx.clickBtn('Далее')
      expect(ctx.body().textContent).toContain('Шаг 1 из 3 · Описание')
      expect(ctx.body().querySelector('#pw-err-name')?.textContent).toContain('Укажите название проекта.')
      expect(ctx.body().querySelector('#pw-err-code')?.textContent).toContain('Укажите код проекта.')

      const nameInput = await ctx.setInputByLabel('Название проекта', 'Открытие филиала')
      await ctx.setInputByLabel('Код проекта', 'branch-01')
      await ctx.setInputByLabel('Цель', 'Запуск продаж')
      expect(nameInput.getAttribute('aria-invalid')).toBeNull()
      expect(ctx.body().querySelector('.wizard-cover__title')?.textContent).toBe('Открытие филиала')
      expect(ctx.body().querySelector('.wizard-cover__sub')?.textContent).toContain('BRANCH-01')

      await ctx.clickBtn('Далее')
      expect(ctx.body().textContent).toContain('Шаг 2 из 3 · Участники и доступ')
    } finally {
      ctx.wrapper.unmount()
    }
  })

  it('persists draft on close/reopen, restores step and text, and resets via discard button', async () => {
    const ctx = await mountWizard()
    try {
      await ctx.setInputByLabel('Название проекта', 'Черновой проект')
      await ctx.setInputByLabel('Код проекта', 'DRAFT-01')
      await ctx.setInputByLabel('Описание', 'Сохранится при выходе')
      await ctx.clickBtn('Далее')
      expect(ctx.body().textContent).toContain('Шаг 2 из 3 · Участники и доступ')

      // Close wizard and reopen
      ctx.show.value = false
      await flushPromises()
      await nextTick()
      ctx.show.value = true
      await flushPromises()
      await nextTick()

      expect(ctx.body().textContent).toContain('Шаг 2 из 3 · Участники и доступ')
      expect(ctx.body().textContent).toContain('Черновик сохранён')
      expect(sessionStorage.getItem(getDraftStorageKey())).toContain('Черновой проект')

      await ctx.clickBtn('Назад')
      expect(ctx.body().textContent).toContain('Шаг 1 из 3 · Описание')
      const desc = Array.from(ctx.body().querySelectorAll('textarea'))[0] as HTMLTextAreaElement
      expect(desc.value).toBe('Сохранится при выходе')

      await ctx.clickBtn('Сбросить черновик')
      expect(sessionStorage.getItem(getDraftStorageKey())).toBeNull()
      expect(ctx.body().querySelector('.wizard-cover__title')?.textContent).toBe('Новый проект')
    } finally {
      ctx.wrapper.unmount()
    }
  })

  it('explains duplicate participant on step 1 and renders collapsible team list', async () => {
    seedDraft({
      step: 1,
      name: 'Проект Команда',
      code: 'TEAM-01',
      moderators: [MOD_ID],
      members: [MOD_ID, MEMBER_ID],
    })
    const ctx = await mountWizard()
    try {
      expect(ctx.body().textContent).toContain('Шаг 2 из 3 · Участники и доступ')
      await ctx.clickBtn('Далее')
      expect(ctx.body().textContent).toContain('Шаг 2 из 3 · Участники и доступ')
      expect(ctx.body().textContent).toContain('уже указан')

      const details = ctx.body().querySelector('details.wizard-roster')
      expect(details).not.toBeNull()
      expect(details?.textContent).toContain('Выбранные сотрудники · 3')
      expect(details?.textContent).toContain('Алексей Морозов')
      expect(details?.textContent).toContain('Борис Волков')

      // Remove duplicate member via collapsible roster button
      const removeBtn = Array.from(details!.querySelectorAll('button')).find((b) =>
        b.getAttribute('aria-label')?.includes('Алексей Морозов'),
      )
      removeBtn?.click()
      await flushPromises()
      await nextTick()
      expect(details?.textContent).toContain('Выбранные сотрудники · 2')

      await ctx.clickBtn('Далее')
      expect(ctx.body().textContent).toContain('Шаг 3 из 3 · Инструменты и сводка')
    } finally {
      ctx.wrapper.unmount()
    }
  })

  it('explains missing owner on step 1 when session identity is unavailable', async () => {
    const ctx = await mountWizard({ withIdentity: false })
    try {
      await ctx.setInputByLabel('Название проекта', 'Без владельца')
      await ctx.setInputByLabel('Код проекта', 'NOOWN-01')
      await ctx.clickBtn('Далее')
      expect(ctx.body().textContent).toContain('Шаг 2 из 3 · Участники и доступ')

      await ctx.clickBtn('Далее')
      expect(ctx.body().textContent).toContain('Шаг 2 из 3 · Участники и доступ')
      expect(ctx.body().textContent).toContain('Не удалось определить руководителя')
    } finally {
      ctx.wrapper.unmount()
    }
  })

  it('prevents double submission and clears draft on successful creation (including degraded provisioning)', async () => {
    seedDraft({
      step: 2,
      name: 'Северный склад',
      code: 'NORTH-01',
      goal: 'Открытие',
      visibility: 'internal_company',
      moderators: [MOD_ID],
      members: [MEMBER_ID],
      guests: [GUEST_ID],
    })
    let resolveCreate!: (val: unknown) => void
    mockCall.mockImplementation((op: string) => {
      if (op === 'org.users.index') return Promise.resolve({ data: sampleUsers })
      if (op === 'projects.project.create') {
        return new Promise((resolve) => {
          resolveCreate = resolve
        })
      }
      return Promise.reject(new Error(`Unexpected: ${op}`))
    })

    const ctx = await mountWizard()
    try {
      expect(ctx.body().textContent).toContain('Шаг 3 из 3 · Инструменты и сводка')
      expect(ctx.body().textContent).toContain('Модераторов: 1 · Участников: 1 · Гостей: 1')

      const submitBtn = ctx.findBtn('Создать проект')!
      submitBtn.click()
      submitBtn.click()
      await nextTick()

      const createCalls = mockCall.mock.calls.filter(([op]) => op === 'projects.project.create')
      expect(createCalls).toHaveLength(1)
      expect(createCalls[0]![1]).toMatchObject({
        code: 'NORTH-01',
        name: 'Северный склад',
        visibility: 'internal_company',
        memberRefs: [
          { userId: MOD_ID, role: 'project_moderator' },
          { userId: MEMBER_ID, role: 'project_member' },
          { userId: GUEST_ID, role: 'external_guest' },
        ],
      })

      resolveCreate({
        data: {
          id: PROJECT_ID,
          version: 1,
          operation_id: OP_ID,
          provisioning_state: 'degraded',
        },
      })
      await flushPromises()
      await nextTick()

      expect(ctx.createdIds).toEqual([PROJECT_ID])
      expect(sessionStorage.getItem(getDraftStorageKey())).toBeNull()
    } finally {
      ctx.wrapper.unmount()
    }
  })

  it.each([
    { status: 403, title: 'Forbidden', expectText: 'Недостаточно прав' },
    { status: 409, title: 'Conflict', expectText: 'уже существует', actionLabel: 'К описанию' },
    { status: 422, title: 'Validation', errors: { code: ['bad'] }, expectText: 'не принял данные' },
  ])('handles HTTP $status preserving input and clearing pending state', async ({
    status,
    title,
    errors,
    expectText,
    actionLabel,
  }) => {
    seedDraft({
      step: 2,
      name: 'Проект Ошибка',
      code: 'ERR-01',
      description: 'Важный текст',
    })
    mockCall.mockImplementation(async (op: string) => {
      if (op === 'org.users.index') return { data: sampleUsers }
      if (op === 'projects.project.create') {
        throw new ApiError({ status, title, errors })
      }
      throw new Error(`Unexpected: ${op}`)
    })

    const ctx = await mountWizard()
    try {
      await ctx.clickBtn('Создать проект')
      const alert = ctx.body().querySelector('[role="alert"]')
      expect(alert?.textContent).toContain(expectText)
      // Pending cleared so button returns to normal label and input stays saved
      expect(ctx.findBtn('Создать проект')).not.toBeNull()
      expect(ctx.findBtn('Повторить создание')).toBeNull()
      expect(sessionStorage.getItem(getDraftStorageKey())).toContain('Важный текст')
      if (actionLabel) {
        await ctx.clickBtn(actionLabel)
        expect(ctx.body().textContent).toContain('Шаг 1 из 3 · Описание')
      }
    } finally {
      ctx.wrapper.unmount()
    }
  })

  it('retains idempotency key and payload on network failure and retries identically', async () => {
    seedDraft({
      step: 2,
      name: 'Сетевой проект',
      code: 'NET-01',
      goal: 'Проверка повтора',
    })
    const calls: { body: unknown; key: string }[] = []
    mockCall.mockImplementation(async (op: string, body: unknown, headers: { idempotencyKey?: string }) => {
      if (op === 'org.users.index') return { data: sampleUsers }
      if (op === 'projects.project.create') {
        calls.push({ body, key: headers.idempotencyKey ?? '' })
        if (calls.length === 1) throw new TypeError('Network error')
        return {
          data: {
            id: PROJECT_ID,
            version: 1,
            operation_id: OP_ID,
            provisioning_state: 'ready',
          },
        }
      }
      throw new Error(`Unexpected: ${op}`)
    })

    const ctx = await mountWizard()
    try {
      await ctx.clickBtn('Создать проект')
      expect(ctx.body().querySelector('[role="alert"]')?.textContent).toContain('Ответ от сервера не получен')
      expect(ctx.findBtn('Повторить создание')).not.toBeNull()
      // Navigation and discard locked while outcome is uncertain
      expect(ctx.findBtn('Назад')?.hasAttribute('disabled')).toBe(true)
      expect(ctx.findBtn('Сбросить черновик')).toBeNull()

      await ctx.clickBtn('Повторить создание')
      expect(calls).toHaveLength(2)
      expect(calls[1]!.key).toBeTruthy()
      expect(calls[1]!.key).toBe(calls[0]!.key)
      expect(calls[1]!.body).toEqual(calls[0]!.body)
      expect(ctx.createdIds).toEqual([PROJECT_ID])
    } finally {
      ctx.wrapper.unmount()
    }
  })

  it('restores the original command across remounts and command_busy until success', async () => {
    seedDraft({ step: 2, code: 'RETRY', name: 'Поставка', members: [MEMBER_ID], tags: 'a, b' })
    const first = await mountWizard()
    try {
      mockCall.mockRejectedValueOnce(new TypeError('Lost response'))
      await first.clickBtn('Создать проект')
      expect(first.findBtn('Повторить создание')).not.toBeNull()
    } finally {
      first.wrapper.unmount()
    }

    const other = await mountWizard({ companyId: '01941234-bbbb-7000-8000-000000000011' })
    try {
      expect(other.findBtn('Повторить создание')).toBeNull()
      expect(other.body().textContent).not.toContain('Поставка')
    } finally {
      other.wrapper.unmount()
    }

    const second = await mountWizard()
    try {
      mockCall.mockRejectedValueOnce(new ApiError({ status: 409, error_code: 'projects.command_busy' }))
      await second.clickBtn('Повторить создание')
      expect(second.findBtn('Назад')?.disabled).toBe(true)
      expect(second.findBtn('К описанию')).toBeNull()
      expect(second.body().textContent).toContain('Повторите')
    } finally {
      second.wrapper.unmount()
    }

    const third = await mountWizard()
    try {
      await third.clickBtn('Повторить создание')
      const commands = mockCall.mock.calls.filter(([op]) => op === 'projects.project.create')
        .map(([, body, headers]) => ({ body, key: headers.idempotencyKey }))
      expect(commands[0]?.key).toBeTruthy()
      expect(commands[0]?.body).toMatchObject({ code: 'RETRY', memberRefs: [{ userId: MEMBER_ID }] })
      expect(commands).toEqual([commands[0], commands[0], commands[0]])
      expect(third.createdIds).toEqual([PROJECT_ID])
      expect(sessionStorage.length).toBe(0)
    } finally {
      third.wrapper.unmount()
    }
  })

  it.each([false, true])('pins the summary and preserves another tab’s draft during retry (remount %s)', async (remount) => {
    const key = getDraftStorageKey()
    seedDraft({ step: 2, code: 'RETRY', name: 'Поставка' })
    let ctx = await mountWizard()
    try {
      ctx.body().querySelector<HTMLElement>('.draft-options .n-checkbox')!.click()
      await nextTick()
      expect(localStorage.getItem(key)).toContain('RETRY')
      mockCall.mockRejectedValueOnce(new TypeError('Lost response'))
      await ctx.clickBtn('Создать проект')

      const remote = JSON.stringify({
        value: JSON.stringify({ ...createEmptyProjectDraft(), step: 2, code: 'OTHER', name: 'Закупки' }),
        expires: Date.now() + 60_000,
      })
      if (remount) ctx.wrapper.unmount()
      localStorage.setItem(key, remote)
      window.dispatchEvent(new StorageEvent('storage', { key, newValue: remote }))
      if (remount) ctx = await mountWizard()
      await flushPromises()
      expect(ctx.findBtn('Загрузить другой')).toBeNull()
      expect(ctx.body().querySelector('.wizard-cover__sub')?.textContent).toContain('RETRY')
      expect(ctx.body().textContent).not.toContain('OTHER')
      await ctx.clickBtn('Повторить создание')
      expect(mockCall.mock.calls.at(-1)?.[1]).toMatchObject({ code: 'RETRY' })
      expect(ctx.createdIds).toEqual([PROJECT_ID])
      expect(localStorage.getItem(key)).toBe(remote)
    } finally {
      ctx.wrapper.unmount()
    }
  })

  it('does not claim the draft was saved during a shared draft conflict', async () => {
    seedDraft({ step: 2, code: 'MINE', name: 'Мой проект' })
    const ctx = await mountWizard()
    try {
      ctx.body().querySelector<HTMLElement>('.draft-options .n-checkbox')!.click()
      await nextTick()
      const key = getDraftStorageKey()
      localStorage.removeItem(key)
      window.dispatchEvent(new StorageEvent('storage', { key }))
      await nextTick()
      expect(ctx.findBtn('Загрузить другой')).not.toBeNull()
      expect(ctx.body().textContent).not.toContain('Черновик сохранён')
    } finally {
      ctx.wrapper.unmount()
    }
  })

  it('only dispatches creation after the command can be saved for replay', async () => {
    seedDraft({ step: 2, code: 'SAFE', name: 'Поставка' })
    const ctx = await mountWizard()
    try {
      vi.spyOn(sessionStorage, 'setItem').mockImplementationOnce(() => {
        throw new DOMException('QuotaExceededError', 'QuotaExceededError')
      })
      await ctx.clickBtn('Создать проект')
      expect(ctx.body().textContent).toContain('Проверьте доступ к хранилищу вкладки')
      expect(mockCall.mock.calls.some(([op]) => op === 'projects.project.create')).toBe(false)
      expect(sessionStorage.getItem(getDraftStorageKey())).toContain('SAFE')
      await ctx.clickBtn('Создать проект')
      expect(ctx.createdIds).toEqual([PROJECT_ID])
      expect(sessionStorage.length).toBe(0)
    } finally {
      ctx.wrapper.unmount()
    }
  })

  it('warns when roster is unavailable and surfaces draft storage failures', async () => {
    const failingStorage = createMemoryStorage()
    failingStorage.setItem = () => {
      throw new DOMException('QuotaExceededError', 'QuotaExceededError')
    }
    vi.stubGlobal('sessionStorage', failingStorage)
    vi.stubGlobal('localStorage', failingStorage)
    mockCall.mockImplementation(async (op: string) => {
      if (op === 'org.users.index') throw new Error('Directory down')
      throw new Error(`Unexpected: ${op}`)
    })

    const ctx = await mountWizard()
    try {
      await ctx.setInputByLabel('Название проекта', 'Офлайн проект')
      await ctx.setInputByLabel('Код проекта', 'OFF-01')
      expect(ctx.body().textContent).toContain('Не удалось сохранить черновик')
      expect(ctx.body().textContent).not.toContain('Черновик сохранён')

      await ctx.clickBtn('Далее')
      expect(ctx.body().textContent).toContain('Список сотрудников недоступен')
    } finally {
      ctx.wrapper.unmount()
    }
  })
})
