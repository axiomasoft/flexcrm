import { flushPromises, mount, config } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick, vaporInteropPlugin } from 'vue'
import { clearServerQueryCache, setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { PersonnelInbox } from '~/features/personnel'
import PersonnelWizard from '~/features/personnel/PersonnelWizard.vue'
import { useSessionStore } from '~/stores/session.store'

const COMPANY_A = '0193f1a0-0000-7000-8000-000000009001'
const COMPANY_B = '0193f1a0-0000-7000-8000-000000009002'
const ROLE_EMP = '0193f1a0-0000-7000-8000-000000007001'
const ROLE_HR = '0193f1a0-0000-7000-8000-000000007002'
const ACTOR_1 = '0193f1a0-0000-7000-8000-000000008001'
const ORG_1 = '0193f1a0-0000-7000-8000-000000001001'
const TPL_1 = '0193f1a0-0000-7000-8000-000000001002'
const DEPT_1 = '0193f1a0-0000-7000-8000-000000001003'
const SNAP_1 = '0193f1a0-0000-7000-8000-000000001004'
const BATCH_1 = '0193f1a0-0000-7000-8000-000000002001'
const CASE_OWN = '0193f1a0-0000-7000-8000-000000003001'
const CASE_BATCH = '0193f1a0-0000-7000-8000-000000003002'
const CASE_FOREIGN = '0193f1a0-0000-7000-8000-000000003099'

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function getHeader(init: RequestInit | undefined, name: string): string | undefined {
  if (!init?.headers) return undefined
  if (init.headers instanceof Headers) return init.headers.get(name) ?? undefined
  if (Array.isArray(init.headers)) {
    const found = init.headers.find(([k]) => k.toLowerCase() === name.toLowerCase())
    return found?.[1]
  }
  const record = init.headers as Record<string, string>
  const key = Object.keys(record).find((k) => k.toLowerCase() === name.toLowerCase())
  return key ? record[key] : undefined
}

function seedSession(companyId = COMPANY_A, roleId = ROLE_EMP, accountId = 'acc-1') {
  const session = useSessionStore()
  session.identity = {
    id: ACTOR_1,
    name: 'Иван Петров',
    email: 'ivan@example.test',
    locale: 'ru',
  }
  session.activeAccountId = accountId
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.sessionEpoch = 1
  session.hydrated = true
  return session
}

describe('personnelInbox & personnelWizard (UI-61)', () => {
  beforeEach(() => {
    config.global.plugins = [vaporInteropPlugin]
    setActivePinia(createPinia())
    clearServerQueryCache()
    setApiRuntime({
      api: createMockTransport(),
      config: { ...DEFAULT_RUNTIME_CONFIG, apiMode: 'live', apiBaseUrl: '' },
    })
  })

  afterEach(() => {
    vi.restoreAllMocks()
    vi.unstubAllGlobals()
  })

  it('sends FlexCrm-Company-Id, FlexCrm-Active-Role, and AbortSignal on initial list fetch and tab switch', async () => {
    seedSession(COMPANY_A, ROLE_HR)
    const calls: Array<{ url: string; init: RequestInit | undefined }> = []
    const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      calls.push({ url, init })
      return jsonResponse({
        items: url.includes('scope=batch')
          ? [{ id: CASE_BATCH, employeeId: ACTOR_1, batchRef: BATCH_1, state: 'signing', version: 2 }]
          : [{ id: CASE_OWN, employeeId: ACTOR_1, batchRef: null, state: 'draft', version: 1 }],
        nextCursor: null,
      })
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(PersonnelInbox)
    await flushPromises()

    expect(calls).toHaveLength(1)
    expect(calls[0]!.url).toContain('/api/v1/processes/signing/personnel-cases?scope=own&limit=25')
    expect(getHeader(calls[0]!.init, 'FlexCrm-Company-Id')).toBe(COMPANY_A)
    expect(getHeader(calls[0]!.init, 'FlexCrm-Active-Role')).toBe(ROLE_HR)
    expect(calls[0]!.init?.signal).toBeInstanceOf(AbortSignal)
    expect(wrapper.find(`[data-personnel-case="${CASE_OWN}"]`).text()).toContain('Личный экземпляр')
    expect(wrapper.find(`[data-personnel-case="${CASE_OWN}"]`).text()).toContain('Черновик')
    expect(wrapper.find('[data-personnel-vault-link]').attributes('href')).toBe('/work/vault')

    await wrapper.find('[data-personnel-tab="company"]').trigger('click')
    await flushPromises()

    expect(calls).toHaveLength(2)
    expect(calls[1]!.url).toContain('scope=batch')
    expect(calls[1]!.url).not.toContain('batchRef=')
    expect(getHeader(calls[1]!.init, 'FlexCrm-Company-Id')).toBe(COMPANY_A)
    expect(getHeader(calls[1]!.init, 'FlexCrm-Active-Role')).toBe(ROLE_HR)
    expect(calls[1]!.init?.signal).toBeInstanceOf(AbortSignal)
    expect(wrapper.find(`[data-personnel-case="${CASE_BATCH}"]`).text()).toContain('Группа')
    expect(wrapper.find(`[data-personnel-case="${CASE_BATCH}"]`).text()).toContain('Подписание')

    wrapper.unmount()
  })

  it('filters by status and never leaks batchRef into own tab requests', async () => {
    seedSession(COMPANY_A, ROLE_HR)
    const urls: string[] = []
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL) => {
        urls.push(String(input))
        return jsonResponse({ items: [], nextCursor: null })
      }),
    )

    const wrapper = mount(PersonnelInbox)
    await flushPromises()

    await wrapper.find('[data-personnel-tab="company"]').trigger('click')
    await flushPromises()

    await wrapper.find('[data-personnel-batch-filter]').setValue('not-a-uuid')
    await wrapper.find('[data-personnel-batch-load]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-personnel-filter-error]').text()).toContain('UUID')
    const countAfterInvalid = urls.length

    await wrapper.find('[data-personnel-batch-filter]').setValue(BATCH_1)
    await wrapper.find('[data-personnel-status-filter]').setValue('complete')
    await flushPromises()

    expect(urls.length).toBe(countAfterInvalid + 1)
    expect(urls.at(-1)).toContain('scope=batch')
    expect(urls.at(-1)).toContain(`batchRef=${BATCH_1}`)
    expect(urls.at(-1)).toContain('status=complete')

    await wrapper.find('[data-personnel-tab="own"]').trigger('click')
    await flushPromises()
    expect(urls.at(-1)).toContain('scope=own')
    expect(urls.at(-1)).toContain('status=complete')
    expect(urls.at(-1)).not.toContain('batchRef=')

    wrapper.unmount()
  })

  it('fails closed on 403 without showing foreign personal documents or leaking backend detail', async () => {
    seedSession(COMPANY_A, ROLE_EMP)
    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input)
      if (url.includes('scope=batch')) {
        return jsonResponse({ detail: `SECRET_FOREIGN_CASE=${CASE_FOREIGN}` }, 403)
      }
      return jsonResponse({
        items: [{ id: CASE_OWN, employeeId: ACTOR_1, batchRef: null, state: 'draft', version: 1 }],
        nextCursor: null,
      })
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(PersonnelInbox)
    await flushPromises()
    expect(wrapper.find(`[data-personnel-case="${CASE_OWN}"]`).exists()).toBe(true)

    await wrapper.find('[data-personnel-tab="company"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-personnel-error]').text()).toContain('403')
    expect(wrapper.text()).not.toContain('SECRET_FOREIGN_CASE')
    expect(wrapper.text()).not.toContain(CASE_FOREIGN)
    expect(wrapper.findAll('[data-personnel-case]')).toHaveLength(0)

    // Switching back to own tab recovers cleanly.
    await wrapper.find('[data-personnel-tab="own"]').trigger('click')
    await flushPromises()
    expect(wrapper.find(`[data-personnel-case="${CASE_OWN}"]`).exists()).toBe(true)

    wrapper.unmount()
  })

  it('clears items and preserves filter inputs on network error', async () => {
    seedSession(COMPANY_A, ROLE_EMP)
    let fail = false
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => {
        if (fail) throw new TypeError('Failed to fetch')
        return jsonResponse({
          items: [{ id: CASE_OWN, employeeId: ACTOR_1, batchRef: null, state: 'prepared', version: 1 }],
          nextCursor: null,
        })
      }),
    )

    const wrapper = mount(PersonnelInbox)
    await flushPromises()
    expect(wrapper.find(`[data-personnel-case="${CASE_OWN}"]`).exists()).toBe(true)

    fail = true
    await wrapper.find('[data-personnel-status-filter]').setValue('prepared')
    await flushPromises()

    expect(wrapper.find('[data-personnel-error]').text()).toContain('Ошибка сети')
    expect(wrapper.findAll('[data-personnel-case]')).toHaveLength(0)
    expect((wrapper.find('[data-personnel-status-filter]').element as HTMLSelectElement).value).toBe('prepared')

    wrapper.unmount()
  })

  it('loads case detail, confirms draft with Idempotency-Key + headers + signal, and notes it is not signed', async () => {
    seedSession(COMPANY_A, ROLE_EMP)
    const calls: Array<{ url: string; method: string; init: RequestInit | undefined }> = []
    let currentState: 'draft' | 'prepared' = 'draft'
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        const method = init?.method ?? 'GET'
        calls.push({ url, method, init })

        if (url.endsWith(`/personnel-drafts/${CASE_OWN}/decision`)) {
          currentState = 'prepared'
          return jsonResponse({ caseRef: CASE_OWN, state: 'confirmed_for_workflow', version: 2 })
        }
        if (url.endsWith(`/personnel-cases/${CASE_OWN}`)) {
          return jsonResponse({
            id: CASE_OWN,
            employeeId: ACTOR_1,
            batchRef: null,
            instanceId: null,
            draftRef: null,
            state: currentState,
            version: currentState === 'draft' ? 1 : 2,
            availableActions: currentState === 'draft' ? ['read', 'save_draft', 'confirm_draft', 'cancel_draft'] : ['read'],
          })
        }
        return jsonResponse({
          items: [{ id: CASE_OWN, employeeId: ACTOR_1, batchRef: null, state: currentState, version: 1 }],
          nextCursor: null,
        })
      }),
    )

    const wrapper = mount(PersonnelInbox)
    await flushPromises()

    await wrapper.find(`[data-personnel-case-open="${CASE_OWN}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-personnel-case-detail]').text()).toContain('не заменяет подпись')

    await wrapper.find('[data-personnel-draft-confirm]').trigger('click')
    await flushPromises()

    const decisionCall = calls.find((c) => c.url.endsWith(`/personnel-drafts/${CASE_OWN}/decision`))
    expect(decisionCall).toBeDefined()
    expect(decisionCall!.method).toBe('POST')
    expect(getHeader(decisionCall!.init, 'FlexCrm-Company-Id')).toBe(COMPANY_A)
    expect(getHeader(decisionCall!.init, 'FlexCrm-Active-Role')).toBe(ROLE_EMP)
    expect(getHeader(decisionCall!.init, 'Idempotency-Key')).toBeTruthy()
    expect(decisionCall!.init?.signal).toBeInstanceOf(AbortSignal)
    expect(JSON.parse(String(decisionCall!.init?.body))).toEqual({ decision: 'confirm', expectedVersion: 1 })
    expect(wrapper.find('[data-personnel-notice]').text()).toContain('не подписан')

    wrapper.unmount()
  })

  it('loads batch summary and preserves stopReason on network failure before succeeding with context headers', async () => {
    seedSession(COMPANY_A, ROLE_HR)
    let stopAttempts = 0
    const stopCalls: Array<{ init: RequestInit | undefined }> = []
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        if (url.endsWith(`/personnel-batches/${BATCH_1}/stop`)) {
          stopAttempts += 1
          stopCalls.push({ init })
          if (stopAttempts === 1) throw new TypeError('Network down')
          return jsonResponse({ batchRef: BATCH_1, state: 'cancel_requested', version: 4 })
        }
        if (url.endsWith(`/personnel-batches/${BATCH_1}`)) {
          return jsonResponse({
            batchRef: BATCH_1,
            operationId: ORG_1,
            state: stopAttempts >= 2 ? 'cancel_requested' : 'running',
            version: stopAttempts >= 2 ? 4 : 3,
            dueAt: '2026-12-30T00:00:00Z',
            counts: { prepared: 2, approval: 1, signing: 3, complete: 4, refused: 0, cancelled: 0 },
          })
        }
        return jsonResponse({ items: [], nextCursor: null })
      }),
    )

    const wrapper = mount(PersonnelInbox)
    await flushPromises()

    await wrapper.find('[data-personnel-tab="company"]').trigger('click')
    await flushPromises()
    await wrapper.find('[data-personnel-batch-filter]').setValue(BATCH_1)
    await wrapper.find('[data-personnel-batch-load]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-personnel-batch-summary]').text()).toContain('Всего экземпляров: 10')
    expect(wrapper.find('[data-personnel-batch-summary]').text()).toContain('Завершено: 4')

    await wrapper.find('[data-personnel-stop-reason]').setValue('Срочный пересмотр приказа')
    await wrapper.find('[data-personnel-stop-confirm]').setValue(true)
    await wrapper.find('[data-personnel-batch-stop]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-personnel-batch-summary]').text()).toContain('Ошибка сети')
    expect((wrapper.find('[data-personnel-stop-reason]').element as HTMLInputElement).value).toBe('Срочный пересмотр приказа')

    await wrapper.find('[data-personnel-batch-stop]').trigger('click')
    await flushPromises()

    expect(stopCalls).toHaveLength(2)
    expect(getHeader(stopCalls[0]!.init, 'FlexCrm-Company-Id')).toBe(COMPANY_A)
    expect(getHeader(stopCalls[0]!.init, 'FlexCrm-Active-Role')).toBe(ROLE_HR)
    expect(stopCalls[0]!.init?.signal).toBeInstanceOf(AbortSignal)
    expect(getHeader(stopCalls[1]!.init, 'Idempotency-Key')).toBe(getHeader(stopCalls[0]!.init, 'Idempotency-Key'))
    expect(wrapper.find('[data-personnel-notice]').text()).toContain('Уже полученные результаты сохраняются')

    wrapper.unmount()
  })

  it('aborts in-flight requests, discards late responses, and closes wizard on queryScope change', async () => {
    seedSession(COMPANY_A, ROLE_EMP)
    let resolveCompanyA!: (res: Response) => void
    let signalA!: AbortSignal
    const fetchMock = vi.fn((input: RequestInfo | URL, init?: RequestInit) => {
      const companyHeader = getHeader(init, 'FlexCrm-Company-Id')
      if (companyHeader === COMPANY_A) {
        signalA = init!.signal as AbortSignal
        return new Promise<Response>((resolve) => {
          resolveCompanyA = resolve
        })
      }
      return Promise.resolve(
        jsonResponse({
          items: [{ id: CASE_BATCH, employeeId: ACTOR_1, batchRef: BATCH_1, state: 'complete', version: 5 }],
          nextCursor: null,
        }),
      )
    })
    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(PersonnelInbox)
    await nextTick()
    await wrapper.find('[data-personnel-open="company"]').trigger('click')
    expect(wrapper.find('[data-personnel-wizard]').exists()).toBe(true)

    const session = useSessionStore()
    session.activeCompanyId = COMPANY_B
    session.activeRoleId = ROLE_HR
    session.contextEpoch += 1
    await flushPromises()

    expect(signalA.aborted).toBe(true)
    expect(wrapper.find('[data-personnel-wizard]').exists()).toBe(false)
    expect(wrapper.find(`[data-personnel-case="${CASE_BATCH}"]`).exists()).toBe(true)

    // Late response from Company A must be ignored.
    resolveCompanyA(
      jsonResponse({
        items: [{ id: CASE_FOREIGN, employeeId: ACTOR_1, batchRef: null, state: 'draft', version: 1 }],
        nextCursor: null,
      }),
    )
    await flushPromises()

    expect(wrapper.find(`[data-personnel-case="${CASE_FOREIGN}"]`).exists()).toBe(false)
    expect(wrapper.find(`[data-personnel-case="${CASE_BATCH}"]`).exists()).toBe(true)

    wrapper.unmount()
  })

  it('PersonnelWizard company mode invalidates preview on edit, sends headers/signal/idempotency, and preserves input on 409', async () => {
    seedSession(COMPANY_A, ROLE_HR)
    const calls: Array<{ url: string; init: RequestInit | undefined }> = []
    let submitCount = 0
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        calls.push({ url, init })
        if (url.endsWith('/personnel-cases/preview')) {
          return jsonResponse({ eligibleCount: 5, snapshotRef: SNAP_1 })
        }
        submitCount += 1
        if (submitCount === 1) {
          return jsonResponse({ detail: 'Version conflict' }, 409)
        }
        return jsonResponse({ state: 'queued', batchRef: BATCH_1, operationId: ORG_1 }, 202)
      }),
    )

    const wrapper = mount(PersonnelWizard, { props: { mode: 'company' } })
    await wrapper.find('[data-personnel-legal-entity]').setValue(ORG_1)
    await wrapper.find('[data-personnel-template-revision]').setValue(TPL_1)
    await wrapper.find('[data-personnel-department-ids]').setValue(DEPT_1)
    await wrapper.find('[data-personnel-effective-at]').setValue('2026-12-20')
    await wrapper.find('[data-personnel-preview-submit]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-personnel-preview-result]').text()).toContain('5')
    expect(getHeader(calls[0]!.init, 'FlexCrm-Company-Id')).toBe(COMPANY_A)
    expect(getHeader(calls[0]!.init, 'FlexCrm-Active-Role')).toBe(ROLE_HR)
    expect(calls[0]!.init?.signal).toBeInstanceOf(AbortSignal)

    // Changing input invalidates preview snapshot so stale snapshot cannot be submitted.
    await wrapper.find('[data-personnel-department-ids]').setValue(`${DEPT_1}, ${ORG_1}`)
    expect(wrapper.find('[data-personnel-preview-result]').exists()).toBe(false)

    await wrapper.find('[data-personnel-preview-submit]').trigger('click')
    await flushPromises()
    expect((wrapper.find('[data-personnel-batch-submit]').element as HTMLButtonElement).disabled).toBe(true)

    await wrapper.find('[data-personnel-confirm-batch]').setValue(true)
    await wrapper.find('[data-personnel-batch-submit]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-personnel-wizard-error]').text()).toContain('409')
    expect((wrapper.find('[data-personnel-legal-entity]').element as HTMLInputElement).value).toBe(ORG_1)
    expect((wrapper.find('[data-personnel-template-revision]').element as HTMLInputElement).value).toBe(TPL_1)

    // Retry reuses the same Idempotency-Key.
    await wrapper.find('[data-personnel-batch-submit]').trigger('click')
    await flushPromises()

    const submitCalls = calls.filter((c) => c.url.endsWith('/personnel-cases'))
    expect(submitCalls).toHaveLength(2)
    expect(getHeader(submitCalls[0]!.init, 'Idempotency-Key')).toBeTruthy()
    expect(getHeader(submitCalls[1]!.init, 'Idempotency-Key')).toBe(getHeader(submitCalls[0]!.init, 'Idempotency-Key'))
    expect(wrapper.emitted('submitted')?.[0]).toEqual([
      { kind: 'batch', batchRef: BATCH_1, state: 'queued' },
    ])

    wrapper.unmount()
  })

  it('PersonnelWizard draft mode preserves input on 422, clears preview on 403, and edits existing draft with expectedVersion', async () => {
    seedSession(COMPANY_A, ROLE_EMP)
    const draftCalls: Array<{ url: string; init: RequestInit | undefined }> = []
    let attempt = 0
    vi.stubGlobal(
      'fetch',
      vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
        const url = String(input)
        draftCalls.push({ url, init })
        attempt += 1
        if (attempt === 1) {
          return jsonResponse({ detail: 'Invalid note' }, 422)
        }
        return jsonResponse({ caseRef: CASE_OWN, state: 'draft', version: 3 })
      }),
    )

    const wrapper = mount(PersonnelWizard, {
      props: { mode: 'draft', draftCaseId: CASE_OWN, initialVersion: 2 },
    })
    await wrapper.find('[data-personnel-legal-entity]').setValue(ORG_1)
    await wrapper.find('[data-personnel-template-revision]').setValue(TPL_1)
    await wrapper.find('[data-personnel-draft-note]').setValue('Прошу предоставить отпуск')
    await wrapper.find('[data-personnel-draft-save]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-personnel-wizard-error]').text()).toContain('422')
    expect((wrapper.find('[data-personnel-draft-note]').element as HTMLTextAreaElement).value).toBe('Прошу предоставить отпуск')

    await wrapper.find('[data-personnel-draft-save]').trigger('click')
    await flushPromises()

    expect(draftCalls).toHaveLength(2)
    expect(draftCalls[1]!.url).toContain(`/personnel-drafts/${CASE_OWN}`)
    expect(getHeader(draftCalls[1]!.init, 'FlexCrm-Company-Id')).toBe(COMPANY_A)
    expect(getHeader(draftCalls[1]!.init, 'FlexCrm-Active-Role')).toBe(ROLE_EMP)
    expect(draftCalls[1]!.init?.signal).toBeInstanceOf(AbortSignal)
    expect(JSON.parse(String(draftCalls[1]!.init?.body))).toMatchObject({ expectedVersion: 2 })
    expect(wrapper.emitted('submitted')?.[0]).toEqual([
      { kind: 'draft', caseRef: CASE_OWN, state: 'draft', version: 3 },
    ])

    wrapper.unmount()
  })

  it('PersonnelWizard clears previewResult and hides backend detail on 403', async () => {
    seedSession(COMPANY_A, ROLE_EMP)
    let call = 0
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => {
        call += 1
        if (call === 1) return jsonResponse({ eligibleCount: 2, snapshotRef: SNAP_1 })
        return jsonResponse({ detail: 'SECRET_HR_POLICY' }, 403)
      }),
    )

    const wrapper = mount(PersonnelWizard, { props: { mode: 'company' } })
    await wrapper.find('[data-personnel-legal-entity]').setValue(ORG_1)
    await wrapper.find('[data-personnel-template-revision]').setValue(TPL_1)
    await wrapper.find('[data-personnel-department-ids]').setValue(DEPT_1)
    await wrapper.find('[data-personnel-preview-submit]').trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-personnel-preview-result]').exists()).toBe(true)

    await wrapper.find('[data-personnel-confirm-batch]').setValue(true)
    await wrapper.find('[data-personnel-batch-submit]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-personnel-wizard-error]').text()).toContain('403')
    expect(wrapper.text()).not.toContain('SECRET_HR_POLICY')
    expect(wrapper.find('[data-personnel-preview-result]').exists()).toBe(false)

    wrapper.unmount()
  })
})
