import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick, vaporInteropPlugin } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import ClientPicker, {
  emptyClientPickerValue,
  extractSalesConflictEntityId,
  isNameOnlyDuplicateMatch,
  type ClientPickerValue,
  type CounterpartyCompany,
  type CounterpartyContact,
  type DuplicateMatch,
  type MergePreviewResult,
  type SalesApi,
  type SalesApiError,
} from '~/features/sales/ClientPicker.vue'
import ClientPanel from '~/features/sales/ClientPanel.vue'
import MergePreview from '~/features/sales/MergePreview.vue'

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
              emit('update:value', raw || null)
            },
          },
          [
            create('option', { value: '' }, props.placeholder || '—'),
            ...(props.options as Array<{ label: string; value: string | number }>).map((opt) =>
              create('option', { key: String(opt.value), value: String(opt.value) }, opt.label),
            ),
          ],
        )
    },
  })
  return {
    ...actual,
    FxSelect: FakeSelect,
  }
})

const CONTACT_1 = '11111111-1111-4111-8111-111111111111'
const CONTACT_2 = '22222222-2222-4222-8222-222222222222'
const COMPANY_1 = '33333333-3333-4333-8333-333333333333'
const COMPANY_2 = '44444444-4444-4444-8444-444444444444'
const LINK_1 = '55555555-5555-4555-8555-555555555555'
const REQ_1 = '66666666-6666-4666-8666-666666666666'

function makeApiError(
  status: number,
  message: string,
  problem: Record<string, unknown> | null = null,
): SalesApiError {
  return Object.assign(new Error(message), {
    status,
    errorCode: typeof problem?.error_code === 'string' ? problem.error_code : null,
    problem,
  })
}

function makeNetworkError(message = 'Failed to fetch'): TypeError {
  return new TypeError(message)
}

function setupSession(companyId = 'comp-a', roleId = 'role-mgr') {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = {
    id: 'user-1',
    name: 'Менеджер',
    email: 'mgr@example.test',
    avatar_url: null,
    locale: 'ru',
    timezone: 'UTC',
  }
  session.activeAccountId = 'acc-1'
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.assertion = 'test-assertion'
  session.assertionExpiresAt = Date.now() + 60 * 60 * 1000
  session.sessionEpoch = 1
  session.contextEpoch = 1

  setApiRuntime({
    api: { mode: 'live' } as never,
    config: { ...DEFAULT_RUNTIME_CONFIG, apiBaseUrl: 'http://localhost' },
  })

  return { pinia, session }
}

function makeMockApi(overrides: Partial<SalesApi> = {}): SalesApi {
  const contact1: CounterpartyContact = {
    id: CONTACT_1,
    full_name: 'Иван Петров',
    primary_phone: '+79990001122',
    primary_email: 'ivan@client.ru',
  }
  const company1: CounterpartyCompany = {
    id: COMPANY_1,
    name: 'ООО «Ромашка»',
    entity_kind: 'rf_org',
    inn: '7707083893',
    kpp: '770701001',
    ogrn: '1027700132195',
    primary_phone: '+74950001122',
    primary_email: 'info@romashka.ru',
  }
  const base = {
    listContacts: vi.fn(async () => [contact1]),
    createContact: vi.fn(async (body) => ({ id: CONTACT_2, ...body })),
    updateContact: vi.fn(async (id, body) => ({ ...contact1, id, ...body })),
    findContactDuplicates: vi.fn(async () => [] as DuplicateMatch[]),
    listCompanies: vi.fn(async () => [company1]),
    createCompany: vi.fn(async (body) => ({ id: COMPANY_2, ...body })),
    updateCompany: vi.fn(async (id, body) => ({ ...company1, id, ...body })),
    findCompanyDuplicates: vi.fn(async () => [] as DuplicateMatch[]),
    getContact: vi.fn(async () => contact1),
    getCompany: vi.fn(async () => company1),
    listContactCompanies: vi.fn(async () => [
      {
        id: LINK_1,
        crm_contact_id: CONTACT_1,
        crm_company_id: COMPANY_1,
        role_label: 'ЛПР',
        position_title: 'Директор',
        is_primary: true,
        is_active: true,
      },
    ]),
    createContactCompanyLink: vi.fn(async (contactId, body) => ({
      id: LINK_1,
      crm_contact_id: contactId,
      crm_company_id: body.crm_company_id,
      is_primary: body.is_primary,
    })),
    listCompanyRequisites: vi.fn(async () => [
      {
        id: REQ_1,
        crm_company_id: COMPANY_1,
        preset_type: 'rf_org' as const,
        full_legal_name: 'ООО «Ромашка»',
        inn: '7707083893',
      },
    ]),
    mergePreview: vi.fn(
      async (entityType, survivorId, victimId): Promise<MergePreviewResult> => ({
        entity_type: entityType,
        survivor_id: survivorId,
        victim_id: victimId,
        expected_versions: { [survivorId]: 2, [victimId]: 3 },
        fields: [
          {
            field: 'full_name',
            survivor_value: 'Иван Петров',
            victim_value: 'И. Петров',
            default_source: 'survivor',
            allowed_sources: ['survivor', 'victim'],
          },
          {
            field: 'primary_phone',
            survivor_value: '+79990001122',
            victim_value: '+79998887766',
            default_source: 'survivor',
            allowed_sources: ['survivor', 'victim'],
          },
        ],
        transferable_links: {
          contact_company_links: 1,
          deals: 2,
          requisites: 1,
        },
      }),
    ),
    mergeEntities: vi.fn(async () => undefined),
  }
  return { ...base, ...overrides } as unknown as SalesApi
}

function mountPicker(
  pinia: ReturnType<typeof createPinia>,
  initialValue: ClientPickerValue,
  api: SalesApi,
) {
  const emittedValues: ClientPickerValue[] = []
  const openedClients: Array<{ entityType: 'contact' | 'company'; id: string }> = []
  const wrapper = mount(ClientPicker, {
    props: {
      modelValue: initialValue,
      api,
      'onUpdate:modelValue': (val: ClientPickerValue) => {
        emittedValues.push(val)
        void wrapper.setProps({ modelValue: val })
      },
      onOpenClient: (payload: { entityType: 'contact' | 'company'; id: string }) => {
        openedClients.push(payload)
      },
    },
    global: { plugins: [pinia, vaporInteropPlugin] },
  })
  return { wrapper, emittedValues, openedClients }
}

afterEach(() => {
  vi.restoreAllMocks()
  vi.unstubAllGlobals()
})

describe('UI-43 helpers', () => {
  it('extracts valid UUID conflict ID from 409 problem payload and rejects non-409/invalid', () => {
    expect(extractSalesConflictEntityId(makeApiError(409, 'dup', { existing_id: CONTACT_1 }))).toBe(CONTACT_1)
    expect(extractSalesConflictEntityId(makeApiError(409, 'dup', { entity_id: COMPANY_1 }))).toBe(COMPANY_1)
    expect(extractSalesConflictEntityId(makeApiError(409, 'dup', { data: { id: CONTACT_2 } }))).toBe(CONTACT_2)
    expect(extractSalesConflictEntityId(makeApiError(409, 'dup', { existing_id: 'not-a-uuid' }))).toBeNull()
    expect(extractSalesConflictEntityId(makeApiError(422, 'bad', { existing_id: CONTACT_1 }))).toBeNull()
  })

  it('detects name-only duplicate matches to prevent automatic merge assumptions', () => {
    expect(
      isNameOnlyDuplicateMatch({
        visibility: 'visible',
        entity_id: CONTACT_1,
        match_score: 0.72,
        matched_signals: ['full_name'],
      }),
    ).toBe(true)
    expect(
      isNameOnlyDuplicateMatch({
        visibility: 'visible',
        entity_id: COMPANY_1,
        match_score: 0.65,
        matched_signals: ['fuzzy_name'],
      }),
    ).toBe(true)
    expect(
      isNameOnlyDuplicateMatch({
        visibility: 'visible',
        entity_id: COMPANY_1,
        match_score: 0.99,
        matched_signals: ['name', 'inn'],
      }),
    ).toBe(false)
    expect(
      isNameOnlyDuplicateMatch({
        visibility: 'restricted',
        match_score: 0.95,
        matched_signals: ['primary_email'],
      }),
    ).toBe(false)
  })
})

describe('UI-43 ClientPicker', () => {
  it('loads contacts/companies and selects an existing client', async () => {
    const { pinia } = setupSession()
    const api = makeMockApi()
    const { wrapper, emittedValues } = mountPicker(pinia, emptyClientPickerValue(), api)
    await flushPromises()

    expect(api.listContacts).toHaveBeenCalledTimes(1)
    expect(api.listCompanies).toHaveBeenCalledTimes(1)

    const contactSelect = wrapper.get('[data-contact-select]')
    await contactSelect.setValue(CONTACT_1)
    expect(emittedValues.at(-1)?.contactId).toBe(CONTACT_1)

    const companySelect = wrapper.get('[data-company-select]')
    await companySelect.setValue(COMPANY_1)
    expect(emittedValues.at(-1)?.companyId).toBe(COMPANY_1)
    expect(wrapper.find('[data-counterparty-separation-note]').exists()).toBe(true)
  })

  it('checks duplicates for contacts and companies, masks restricted matches, and warns on name-only match', async () => {
    const { pinia } = setupSession()
    const api = makeMockApi({
      findContactDuplicates: vi.fn(async () => [
        {
          visibility: 'visible' as const,
          entity_id: CONTACT_1,
          match_score: 0.7,
          matched_signals: ['full_name'],
        },
        {
          visibility: 'restricted' as const,
          match_score: 0.98,
          matched_signals: ['primary_email'],
          owner_department_name: 'Отдел Б',
        },
      ]),
      findCompanyDuplicates: vi.fn(async () => [
        {
          visibility: 'visible' as const,
          entity_id: COMPANY_1,
          match_score: 0.99,
          matched_signals: ['inn'],
        },
      ]),
    })
    const { wrapper } = mountPicker(
      pinia,
      {
        ...emptyClientPickerValue(),
        contactMode: 'new',
        contactName: 'Иван Петров',
        contactEmail: 'ivan@client.ru',
        companyMode: 'new',
        companyName: 'ООО «Ромашка»',
        companyInn: '7707083893',
      },
      api,
    )
    await flushPromises()

    await wrapper.get('[data-duplicate-check-contact]').trigger('click')
    await flushPromises()

    expect(api.findContactDuplicates).toHaveBeenCalledWith(
      { full_name: 'Иван Петров', primary_email: 'ivan@client.ru' },
      expect.any(AbortSignal),
    )
    expect(wrapper.find('[data-name-only-warning-contact]').exists()).toBe(true)
    const items = wrapper.findAll('[data-duplicate-item]')
    expect(items).toHaveLength(2)
    expect(items[1]!.attributes('data-duplicate-visibility')).toBe('restricted')
    expect(items[1]!.text()).toContain('Скрытый контакт')
    expect(items[1]!.text()).toContain('Отдел Б')
    expect(items[1]!.find('button').exists()).toBe(false)

    await wrapper.get('[data-duplicate-check-company]').trigger('click')
    await flushPromises()
    expect(api.findCompanyDuplicates).toHaveBeenCalledWith(
      { name: 'ООО «Ромашка»', inn: '7707083893' },
      expect.any(AbortSignal),
    )
    expect(wrapper.find('[data-name-only-warning-company]').exists()).toBe(false)
    await wrapper.get(`[data-use-company-duplicate="${COMPANY_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.props('modelValue').companyMode).toBe('existing')
    expect(wrapper.props('modelValue').companyId).toBe(COMPANY_1)
  })

  it('handles 409 duplicate on create contact/company by preserving input and navigating to existing record', async () => {
    const { pinia } = setupSession()
    const api = makeMockApi({
      createContact: vi.fn(async () => {
        throw makeApiError(409, 'Contact already exists', { existing_id: CONTACT_1 })
      }),
      createCompany: vi.fn(async () => {
        throw makeApiError(409, 'Company already exists', { entity_id: COMPANY_1 })
      }),
    })
    const { wrapper, openedClients } = mountPicker(
      pinia,
      {
        ...emptyClientPickerValue(),
        contactMode: 'new',
        contactName: 'Иван Петров',
        contactPhone: '+79990001122',
        companyMode: 'new',
        companyName: 'ООО «Ромашка»',
        companyInn: '7707083893',
      },
      api,
    )
    await flushPromises()

    await wrapper.get('[data-create-contact]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-contact-error]').exists()).toBe(true)
    expect(wrapper.props('modelValue').contactName).toBe('Иван Петров')
    expect(wrapper.props('modelValue').contactPhone).toBe('+79990001122')

    await wrapper.get('[data-open-contact-conflict]').trigger('click')
    await flushPromises()
    expect(wrapper.props('modelValue').contactMode).toBe('existing')
    expect(wrapper.props('modelValue').contactId).toBe(CONTACT_1)
    expect(openedClients).toContainEqual({ entityType: 'contact', id: CONTACT_1 })

    await wrapper.get('[data-create-company]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-company-error]').exists()).toBe(true)
    expect(wrapper.props('modelValue').companyInn).toBe('7707083893')
    await wrapper.get('[data-open-company-conflict]').trigger('click')
    await flushPromises()
    expect(wrapper.props('modelValue').companyMode).toBe('existing')
    expect(wrapper.props('modelValue').companyId).toBe(COMPANY_1)
    expect(openedClients).toContainEqual({ entityType: 'company', id: COMPANY_1 })
  })

  it('handles 409 without existing_id without leaking restricted record info', async () => {
    const { pinia } = setupSession()
    const api = makeMockApi({
      createContact: vi.fn(async () => {
        throw makeApiError(409, 'Conflict', {})
      }),
    })
    const { wrapper } = mountPicker(
      pinia,
      {
        ...emptyClientPickerValue(),
        contactMode: 'new',
        contactName: 'Скрытый Дубль',
      },
      api,
    )
    await flushPromises()

    await wrapper.get('[data-create-contact]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-contact-error]').exists()).toBe(true)
    expect(wrapper.find('[data-open-contact-conflict]').exists()).toBe(false)
    expect(wrapper.props('modelValue').contactName).toBe('Скрытый Дубль')
  })

  it('fails closed on 403 for list, duplicate check, and create', async () => {
    const { pinia } = setupSession()
    const listForbiddenApi = makeMockApi({
      listContacts: vi.fn(async () => {
        throw makeApiError(403, 'Forbidden')
      }),
    })
    const listMount = mountPicker(
      pinia,
      { ...emptyClientPickerValue(), contactMode: 'new', contactName: 'Test' },
      listForbiddenApi,
    )
    await flushPromises()
    expect(listMount.wrapper.get('[data-client-picker-error]').text()).toContain('403')
    expect(listMount.wrapper.get('[data-create-contact]').attributes('disabled')).toBeDefined()
    expect(listMount.wrapper.get('[data-duplicate-check-contact]').attributes('disabled')).toBeDefined()

    const createForbiddenApi = makeMockApi({
      findContactDuplicates: vi.fn(async () => {
        throw makeApiError(403, 'Forbidden')
      }),
      createContact: vi.fn(async () => {
        throw makeApiError(403, 'Forbidden')
      }),
    })
    const createMount = mountPicker(
      pinia,
      { ...emptyClientPickerValue(), contactMode: 'new', contactName: 'Test' },
      createForbiddenApi,
    )
    await flushPromises()
    await createMount.wrapper.get('[data-duplicate-check-contact]').trigger('click')
    await flushPromises()
    expect(createMount.wrapper.get('[data-contact-error]').text()).toContain('403')
    expect(createMount.wrapper.find('[data-duplicate-list-contact]').exists()).toBe(false)

    await createMount.wrapper.get('[data-create-contact]').trigger('click')
    await flushPromises()
    expect(createMount.wrapper.get('[data-contact-error]').text()).toContain('403')
    expect(createMount.wrapper.get('[data-create-contact]').attributes('disabled')).toBeDefined()
  })

  it('preserves input on 422 validation errors and reuses Idempotency-Key on network retry', async () => {
    const { pinia } = setupSession()
    const keys: string[] = []
    let attempt = 0
    const api = makeMockApi({
      createContact: vi.fn(async (body, key) => {
        keys.push(key)
        attempt++
        if (attempt === 1) {
          throw makeApiError(422, 'Validation failed', {
            errors: { primary_email: ['Некорректный email'] },
          })
        }
        if (attempt === 2) {
          throw makeNetworkError()
        }
        return { id: CONTACT_2, ...body }
      }),
    })
    const { wrapper } = mountPicker(
      pinia,
      {
        ...emptyClientPickerValue(),
        contactMode: 'new',
        contactName: 'Мария Сидорова',
        contactEmail: 'bad-email',
      },
      api,
    )
    await flushPromises()

    await wrapper.get('[data-create-contact]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-contact-validation]').text()).toContain('primary_email: Некорректный email')
    expect(wrapper.props('modelValue').contactName).toBe('Мария Сидорова')
    expect(wrapper.props('modelValue').contactEmail).toBe('bad-email')

    await wrapper.get('[data-create-contact]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-retry-create-contact]').exists()).toBe(true)
    expect(wrapper.props('modelValue').contactName).toBe('Мария Сидорова')

    await wrapper.get('[data-retry-create-contact]').trigger('click')
    await flushPromises()
    expect(keys[1]).toBe(keys[2])
    expect(wrapper.props('modelValue').contactMode).toBe('existing')
    expect(wrapper.props('modelValue').contactId).toBe(CONTACT_2)
  })

  it('isolates state and aborts in-flight requests on queryScope change', async () => {
    const { pinia, session } = setupSession('comp-a')
    let resolveFirst: ((val: CounterpartyContact[]) => void) | null = null
    let callNum = 0
    const api = makeMockApi({
      listContacts: vi.fn((signal?: AbortSignal) => {
        callNum++
        if (callNum === 1) {
          return new Promise<CounterpartyContact[]>((resolve) => {
            resolveFirst = resolve
            signal?.addEventListener('abort', () => resolve([{ id: CONTACT_1, full_name: 'Stale' }]))
          })
        }
        return Promise.resolve([{ id: CONTACT_2, full_name: 'Компания Б контакт' }])
      }),
    })
    const { wrapper } = mountPicker(pinia, emptyClientPickerValue(), api)
    await nextTick()
    expect(api.listContacts).toHaveBeenCalledTimes(1)

    session.activeCompanyId = 'comp-b'
    session.contextEpoch++
    await flushPromises()

    resolveFirst?.([{ id: CONTACT_1, full_name: 'Stale Company A' }])
    await flushPromises()

    expect(api.listContacts).toHaveBeenCalledTimes(2)
    const optionsText = wrapper.get('[data-contact-select]').text()
    expect(optionsText).toContain('Компания Б контакт')
    expect(optionsText).not.toContain('Stale Company A')
  })
})

describe('UI-43 ClientPanel', () => {
  it('loads contact, links, company, requisites without mutating activeCompanyId and handles Escape/merge', async () => {
    const { pinia, session } = setupSession('comp-session')
    const api = makeMockApi()
    const wrapper = mount(ClientPanel, {
      props: { contactId: CONTACT_1, api, open: true },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await flushPromises()

    expect(session.activeCompanyId).toBe('comp-session')
    expect(wrapper.get('[data-client-panel-title]').text()).toBe('Иван Петров')
    expect(wrapper.get('[data-client-channels]').text()).toContain('+79990001122')
    expect(wrapper.get('[data-client-links]').text()).toContain('ООО «Ромашка»')
    expect(wrapper.get('[data-client-links]').text()).toContain('ЛПР · Директор')

    await wrapper.get('[data-client-panel-merge]').trigger('click')
    expect(wrapper.emitted('open-merge')).toEqual([[{ entityType: 'contact', survivorId: CONTACT_1 }]])

    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    expect(wrapper.emitted('close')).toHaveLength(1)
  })

  it('fails closed on 403 for contact, while keeping contact visible when requisites return 403', async () => {
    const { pinia } = setupSession()
    const reqForbiddenApi = makeMockApi({
      listCompanyRequisites: vi.fn(async () => {
        throw makeApiError(403, 'Forbidden')
      }),
    })
    const reqMount = mount(ClientPanel, {
      props: { contactId: CONTACT_1, api: reqForbiddenApi, open: true },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await flushPromises()
    expect(reqMount.find('[data-client-channels]').exists()).toBe(true)
    expect(reqMount.find('[data-client-requisites-forbidden]').exists()).toBe(true)

    const contactForbiddenApi = makeMockApi({
      getContact: vi.fn(async () => {
        throw makeApiError(403, 'Forbidden')
      }),
    })
    const contactMount = mount(ClientPanel, {
      props: { contactId: CONTACT_1, api: contactForbiddenApi, open: true },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await flushPromises()
    expect(contactMount.find('[data-client-panel-forbidden]').exists()).toBe(true)
    expect(contactMount.find('[data-client-channels]').exists()).toBe(false)
  })

  it('preserves edit draft on 422/network and retries with same idempotency key', async () => {
    const { pinia } = setupSession()
    const keys: string[] = []
    let attempt = 0
    const api = makeMockApi({
      updateContact: vi.fn(async (id, body, key) => {
        keys.push(key)
        attempt++
        if (attempt === 1) {
          throw makeApiError(422, 'Invalid', { errors: { full_name: ['Слишком короткое'] } })
        }
        if (attempt === 2) {
          throw makeNetworkError()
        }
        return {
          id,
          full_name: body.full_name ?? 'Иван Петров',
          primary_phone: body.primary_phone ?? null,
          primary_email: body.primary_email ?? null,
        }
      }),
    })
    const wrapper = mount(ClientPanel, {
      props: { contactId: CONTACT_1, api, open: true },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await flushPromises()

    await wrapper.get('[data-client-panel-edit]').trigger('click')
    await wrapper.get('[data-client-edit-name] input').setValue('Иван Новов')
    await wrapper.get('[data-client-edit-save]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-client-edit-validation]').text()).toContain('full_name: Слишком короткое')
    expect((wrapper.get('[data-client-edit-name] input').element as HTMLInputElement).value).toBe('Иван Новов')

    await wrapper.get('[data-client-edit-save]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-client-edit-retry]').exists()).toBe(true)
    await wrapper.get('[data-client-edit-retry]').trigger('click')
    await flushPromises()
    expect(keys[1]).toBe(keys[2])
    expect(wrapper.get('[data-client-panel-title]').text()).toBe('Иван Новов')
    expect(wrapper.emitted('updated')).toEqual([[{ entityType: 'contact', id: CONTACT_1 }]])
  })

  it('supports company mode and resets data on queryScope change', async () => {
    const { pinia, session } = setupSession('comp-a')
    let calls = 0
    const api = makeMockApi({
      getCompany: vi.fn(async () => {
        calls++
        if (calls === 1) {
          return {
            id: COMPANY_1,
            name: 'Компания А',
            entity_kind: 'rf_org' as const,
            inn: '7707083893',
          }
        }
        throw makeApiError(403, 'Forbidden')
      }),
    })
    const wrapper = mount(ClientPanel, {
      props: { entityType: 'company', companyId: COMPANY_1, api, open: true },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await flushPromises()
    expect(wrapper.get('[data-client-panel-title]').text()).toBe('Компания А')

    session.activeCompanyId = 'comp-b'
    session.contextEpoch++
    await flushPromises()
    expect(wrapper.find('[data-client-panel-forbidden]').exists()).toBe(true)
    expect(wrapper.find('[data-client-company-details]').exists()).toBe(false)
  })
})

describe('UI-43 MergePreview', () => {
  it('renders side-by-side preview, updates resulting value, and submits expected_versions, selection and Idempotency-Key', async () => {
    const { pinia } = setupSession()
    const api = makeMockApi()
    const wrapper = mount(MergePreview, {
      props: {
        entityType: 'contact',
        survivorId: CONTACT_1,
        victimId: CONTACT_2,
        api,
        open: true,
      },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await flushPromises()

    expect(wrapper.get('[data-merge-result="primary_phone"]').text()).toBe('+79990001122')
    expect(wrapper.get('[data-merge-links-summary]').text()).toContain('сделки — 2')

    await wrapper.get('[data-merge-radio="primary_phone:victim"]').setValue(true)
    expect(wrapper.get('[data-merge-result="primary_phone"]').text()).toBe('+79998887766')

    await wrapper.get('[data-merge-confirm]').trigger('click')
    await flushPromises()

    expect(api.mergeEntities).toHaveBeenCalledWith(
      'contact',
      {
        survivor_id: CONTACT_1,
        victim_id: CONTACT_2,
        expected_versions: { [CONTACT_1]: 2, [CONTACT_2]: 3 },
        selection: { full_name: 'survivor', primary_phone: 'victim' },
      },
      expect.any(String),
      expect.any(AbortSignal),
    )
    expect(wrapper.emitted('merged')).toEqual([
      [{ entityType: 'contact', survivorId: CONTACT_1, victimId: CONTACT_2 }],
    ])
  })

  it('C17-04 clears the old pair even if the next preview fails', async () => {
    const { pinia } = setupSession()
    const api = makeMockApi()
    const wrapper = mount(MergePreview, {
      props: { entityType: 'contact', survivorId: CONTACT_1, victimId: CONTACT_2, api },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await flushPromises()
    expect(wrapper.find('[data-merge-confirm]').exists()).toBe(true)
    vi.mocked(api.mergePreview).mockRejectedValueOnce(makeNetworkError())
    await wrapper.setProps({ victimId: COMPANY_1 })
    await flushPromises()
    expect(wrapper.find('[data-merge-confirm]').exists()).toBe(false)
    expect(api.mergeEntities).not.toHaveBeenCalled()
    wrapper.unmount()
  })

  it('preserves both records when cancelled or Escape is pressed', async () => {
    const { pinia } = setupSession()
    const api = makeMockApi()
    const wrapper = mount(MergePreview, {
      props: {
        entityType: 'contact',
        survivorId: CONTACT_1,
        victimId: CONTACT_2,
        api,
        open: true,
      },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await flushPromises()

    await wrapper.get('[data-merge-cancel]').trigger('click')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    expect(wrapper.emitted('close')).toHaveLength(2)
    expect(api.mergeEntities).not.toHaveBeenCalled()
  })

  it('handles 409 version conflict, 403 fail-closed, and network retry with same key', async () => {
    const { pinia } = setupSession()
    const keys: string[] = []
    let attempt = 0
    const api = makeMockApi({
      mergeEntities: vi.fn(async (_type, _payload, key) => {
        keys.push(key)
        attempt++
        if (attempt === 1) throw makeApiError(409, 'Version mismatch')
        if (attempt === 2) throw makeNetworkError()
        if (attempt === 3) return undefined
      }),
    })
    const wrapper = mount(MergePreview, {
      props: {
        entityType: 'contact',
        survivorId: CONTACT_1,
        victimId: CONTACT_2,
        api,
        open: true,
      },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await flushPromises()

    await wrapper.get('[data-merge-radio="primary_phone:victim"]').setValue(true)
    await wrapper.get('[data-merge-confirm]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-merge-confirm]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-merge-refresh]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-merge-radio="primary_phone:victim"]').setValue(true)

    await wrapper.get('[data-merge-confirm]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-merge-retry]').exists()).toBe(true)
    expect(wrapper.get('[data-merge-result="primary_phone"]').text()).toBe('+79998887766')

    await wrapper.get('[data-merge-retry]').trigger('click')
    await flushPromises()
    expect(keys[1]).toBe(keys[2])
    expect(wrapper.emitted('merged')).toHaveLength(1)

    const forbiddenApi = makeMockApi({
      mergePreview: vi.fn(async () => {
        throw makeApiError(403, 'Forbidden')
      }),
    })
    const forbiddenWrapper = mount(MergePreview, {
      props: {
        entityType: 'company',
        survivorId: COMPANY_1,
        victimId: COMPANY_2,
        api: forbiddenApi,
        open: true,
      },
      global: { plugins: [pinia, vaporInteropPlugin] },
    })
    await flushPromises()
    expect(forbiddenWrapper.find('[data-merge-forbidden]').exists()).toBe(true)
    expect(forbiddenWrapper.find('[data-merge-confirm]').exists()).toBe(false)
  })
})
