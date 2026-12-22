import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { nextTick } from 'vue'
import {
  ContractWizard,
  RegisterSettings,
  SIGNING_VAULT_UI_PATH,
  SignatureScreen,
  SigningQueue,
  arePriorRequiredPartiesConfirmed,
  canPartyStartAttempt,
  getCurrentActiveParty,
  resolveSafeVaultHref,
  type SigningPartyDraft,
  type SigningQueueParty,
} from '~/features/signing'
import { clearServerQueryCache, setApiRuntime } from '~/core/api/clientSingleton'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'

const ENV_1 = '0193f1a0-0000-7000-8000-000000002001'
const PARTY_1 = '0193f1a0-0000-7000-8000-000000002011'
const PARTY_2 = '0193f1a0-0000-7000-8000-000000002012'
const PROFILE_1 = '0193f1a0-0000-7000-8000-000000002044'
const ATTEMPT_1 = '0193f1a0-0000-7000-8000-000000002055'
const ENTITY_1 = '0193f1a0-0000-7000-8000-000000002057'
const COMPANY_A = '0193f1a0-0000-7000-8000-000000009001'
const COMPANY_B = '0193f1a0-0000-7000-8000-000000009002'
const ACTOR_1 = '0193f1a0-0000-7000-8000-000000008001'
const ROLE_1 = '0193f1a0-0000-7000-8000-000000007001'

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

function setApiMode(apiMode: 'mock' | 'live', apiBaseUrl = ''): void {
  setApiRuntime({
    api: createMockTransport(),
    config: {
      ...DEFAULT_RUNTIME_CONFIG,
      apiMode,
      apiBaseUrl,
    },
  })
}

function makeDraftParties(): SigningPartyDraft[] {
  return [
    {
      partyId: PARTY_2,
      ordinal: 2,
      name: 'Контрагент ООО Альфа',
      authorityRef: 'counterparty',
      required: true,
      isTestParticipant: true,
    },
    {
      partyId: PARTY_1,
      ordinal: 1,
      name: 'Представитель компании',
      authorityRef: 'company-rep',
      required: true,
      isTestParticipant: true,
    },
  ]
}

function makeQueueParties(overrides?: Partial<Record<1 | 2, Partial<SigningQueueParty>>>): SigningQueueParty[] {
  return [
    {
      partyId: PARTY_1,
      ordinal: 1,
      identityRef: '00000000-0000-4000-8000-000000000003',
      authorityRef: 'company-rep',
      name: 'Представитель компании',
      required: true,
      state: 'ready',
      isTestParticipant: true,
      ...overrides?.[1],
    },
    {
      partyId: PARTY_2,
      ordinal: 2,
      identityRef: '00000000-0000-4000-8000-000000000004',
      authorityRef: 'counterparty',
      name: 'Контрагент',
      required: true,
      state: 'waiting',
      isTestParticipant: true,
      ...overrides?.[2],
    },
  ]
}

describe('signingContracts (UI-59)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    const session = useSessionStore()
    session.activeCompanyId = COMPANY_A
    session.activeRoleId = ROLE_1
    session.identity = {
      id: ACTOR_1,
      email: 'signer@example.test',
      name: 'Тестовый Подписант',
      locale: 'ru',
    }
    setApiMode('mock')
    const store = new Map<string, string>()
    const memoryStorage: Storage = {
      get length() {
        return store.size
      },
      clear: () => store.clear(),
      getItem: (key: string) => store.get(key) ?? null,
      key: (index: number) => [...store.keys()][index] ?? null,
      removeItem: (key: string) => {
        store.delete(key)
      },
      setItem: (key: string, value: string) => {
        store.set(key, String(value))
      },
    }
    Object.defineProperty(window, 'localStorage', {
      value: memoryStorage,
      configurable: true,
      writable: true,
    })
  })

  afterEach(() => {
    vi.restoreAllMocks()
    clearServerQueryCache()
    setApiMode('mock')
  })

  describe('resolveSafeVaultHref & sequence helpers', () => {
    it('allows /work/vault and rejects raw API prefixes and unsafe schemes', () => {
      expect(SIGNING_VAULT_UI_PATH).toBe('/work/vault')
      expect(resolveSafeVaultHref('/work/vault')).toBe('/work/vault')
      expect(resolveSafeVaultHref('/work/vault?artifactId=abc')).toBe('/work/vault?artifactId=abc')
      expect(resolveSafeVaultHref(null, ENV_1)).toBe(`/work/vault?envelopeRef=${ENV_1}`)
      expect(resolveSafeVaultHref(undefined, null)).toBe('/work/vault')

      // Must reject the broken API path reported in UI-01 and any unsafe targets.
      expect(resolveSafeVaultHref('/files/signing/safe')).toBeNull()
      expect(resolveSafeVaultHref('/api/v1/files/signing/safe')).toBeNull()
      expect(resolveSafeVaultHref('//evil.example/work/vault')).toBeNull()
      expect(resolveSafeVaultHref('https://evil.example/work/vault')).toBeNull()
      expect(resolveSafeVaultHref('javascript:alert(1)')).toBeNull()
      expect(resolveSafeVaultHref('data:text/html,hi')).toBeNull()
      expect(resolveSafeVaultHref('/work/vault\\..\\secret')).toBeNull()
    })

    it('enforces sequential party ordering strictly', () => {
      const bothReady = makeQueueParties({ 1: { state: 'ready' }, 2: { state: 'ready' } })
      expect(arePriorRequiredPartiesConfirmed(bothReady, 1)).toBe(true)
      expect(arePriorRequiredPartiesConfirmed(bothReady, 2)).toBe(false)
      expect(canPartyStartAttempt(bothReady, bothReady[0]!, 'ready')).toBe(true)
      expect(canPartyStartAttempt(bothReady, bothReady[1]!, 'ready')).toBe(false)
      expect(getCurrentActiveParty(bothReady, 'ready')?.partyId).toBe(PARTY_1)

      const firstConfirmed = makeQueueParties({ 1: { state: 'confirmed' }, 2: { state: 'ready' } })
      expect(arePriorRequiredPartiesConfirmed(firstConfirmed, 2)).toBe(true)
      expect(canPartyStartAttempt(firstConfirmed, firstConfirmed[1]!, 'pending')).toBe(true)
      expect(getCurrentActiveParty(firstConfirmed, 'pending')?.partyId).toBe(PARTY_2)
      expect(getCurrentActiveParty(firstConfirmed, 'complete')).toBeNull()
    })
  })

  describe('ContractWizard', () => {
    it('sorts parties by ordinal, marks test participants, requires confirmation, and emits first party', async () => {
      const wrapper = mount(ContractWizard, {
        props: {
          open: true,
          documentTitle: 'Договор №200',
          counterpartyName: 'ООО Альфа',
          legalEntityName: 'ООО Ромашка',
          requiredFieldsComplete: true,
          parties: makeDraftParties(),
          profileRef: PROFILE_1,
          profileVersion: 2,
          expectedVersion: 1,
          revisionLabel: 'rev-1',
          isDemo: true,
        },
      })

      const rows = wrapper.findAll('[data-testid="wizard-party-order"] > li')
      expect(rows).toHaveLength(2)
      expect(rows[0]!.text()).toContain('#1')
      expect(rows[0]!.text()).toContain('Представитель компании')
      expect(wrapper.find('[data-testid="wizard-party-test-badge-1"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="wizard-party-test-badge-2"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="wizard-demo-notice"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="wizard-review-summary"]').text()).toContain('Представитель компании')

      const submitBtn = wrapper.find('[data-testid="wizard-submit"]')
      expect((submitBtn.element as HTMLButtonElement).disabled).toBe(true)

      await wrapper.find('[data-testid="wizard-test-confirm"]').setValue(true)
      expect((submitBtn.element as HTMLButtonElement).disabled).toBe(false)

      await submitBtn.trigger('click')
      const emitted = wrapper.emitted('submit')
      expect(emitted).toHaveLength(1)
      expect(emitted![0]![0]).toMatchObject({
        partyId: PARTY_1,
        profileRef: PROFILE_1,
        profileVersion: 2,
        expectedVersion: 1,
        confirmed: true,
      })
    })

    it('resets confirmation checkbox when version/revision changes', async () => {
      const wrapper = mount(ContractWizard, {
        props: {
          open: true,
          documentTitle: 'Договор №201',
          counterpartyName: 'ООО Альфа',
          legalEntityName: 'ООО Ромашка',
          requiredFieldsComplete: true,
          parties: makeDraftParties(),
          profileRef: PROFILE_1,
          profileVersion: 1,
          expectedVersion: 1,
          revisionLabel: 'rev-1',
        },
      })

      const checkbox = wrapper.find('[data-testid="wizard-test-confirm"]')
      await checkbox.setValue(true)
      expect((checkbox.element as HTMLInputElement).checked).toBe(true)

      await wrapper.setProps({ expectedVersion: 2, revisionLabel: 'rev-2' })
      await nextTick()

      expect((checkbox.element as HTMLInputElement).checked).toBe(false)
      expect(wrapper.find('[data-testid="wizard-revision-reset-notice"]').exists()).toBe(true)
      expect((wrapper.find('[data-testid="wizard-submit"]').element as HTMLButtonElement).disabled).toBe(true)
    })

    it('closes on Escape and returns focus to initiator, preserving edits on 409/422 errors', async () => {
      const initiator = document.createElement('button')
      document.body.appendChild(initiator)
      const focusSpy = vi.spyOn(initiator, 'focus')

      const wrapper = mount(ContractWizard, {
        attachTo: document.body,
        props: {
          open: true,
          documentTitle: 'Исходный договор',
          counterpartyName: 'ООО Альфа',
          legalEntityName: 'ООО Ромашка',
          requiredFieldsComplete: true,
          parties: makeDraftParties(),
          profileRef: PROFILE_1,
          profileVersion: 1,
          expectedVersion: 1,
          allowFieldEditing: true,
          initiatorEl: initiator,
        },
      })

      const titleInput = wrapper.find('[data-testid="wizard-input-title"]')
      await titleInput.setValue('Отредактированный договор №99')

      await wrapper.setProps({
        errorMessage: 'Конфликт версии (409).',
        errorStatus: 409,
        documentTitle: 'Другое название от сервера',
      })
      await nextTick()

      expect(wrapper.find('[data-testid="wizard-error-banner"]').text()).toContain('Введённые поля сохранены')
      expect((titleInput.element as HTMLInputElement).value).toBe('Отредактированный договор №99')

      window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
      await nextTick()
      expect(wrapper.emitted('close')).toHaveLength(1)
      expect(focusSpy).toHaveBeenCalled()

      wrapper.unmount()
      initiator.remove()
    })
  })

  describe('SigningQueue', () => {
    it('prevents party #2 from jumping ahead of unconfirmed required party #1', async () => {
      const wrapper = mount(SigningQueue, {
        props: {
          envelopeRef: ENV_1,
          envelopeState: 'pending',
          parties: makeQueueParties({
            1: { state: 'ready', latestAttemptState: 'verifying', latestAttemptId: ATTEMPT_1 },
            2: { state: 'ready' }, // Backend bug or stale client state must still be blocked!
          }),
        },
      })

      expect(wrapper.find('[data-testid="start-attempt-2"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="sequence-lock-2"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="active-party-badge-1"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="reconcile-attempt-1"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="cancel-attempt-1"]').exists()).toBe(true)

      await wrapper.find('[data-testid="reconcile-attempt-1"]').trigger('click')
      expect(wrapper.emitted('reconcileAttempt')?.[0]?.[0]).toEqual({
        partyId: PARTY_1,
        attemptId: ATTEMPT_1,
      })

      await wrapper.find('[data-testid="cancel-attempt-1"]').trigger('click')
      expect(wrapper.emitted('cancelAttempt')?.[0]?.[0]).toEqual({
        partyId: PARTY_1,
        attemptId: ATTEMPT_1,
      })
    })

    it('blocks manual drop into complete, distinguishes refused/expired/cancelled, and guards revisionChanged', async () => {
      const wrapper = mount(SigningQueue, {
        props: {
          envelopeRef: ENV_1,
          envelopeState: 'refused',
          refusalReason: 'Неверные реквизиты',
          canRecreateVersion: true,
          viewMode: 'board',
          parties: makeQueueParties({ 1: { state: 'refused' } }),
        },
      })

      expect(wrapper.find('[data-testid="refusal-banner"]').text()).toContain('Неверные реквизиты')
      expect(wrapper.find('[data-testid="recreate-version-btn"]').exists()).toBe(true)

      await wrapper.find('[data-testid="board-try-complete"]').trigger('click')
      expect(wrapper.find('[data-testid="drop-complete-blocked"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="envelope-state"]').text()).toBe('refused')

      await wrapper.setProps({ envelopeState: 'expired' })
      expect(wrapper.find('[data-testid="expired-banner"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="refusal-banner"]').exists()).toBe(false)

      await wrapper.setProps({ envelopeState: 'cancelled' })
      expect(wrapper.find('[data-testid="cancelled-banner"]').exists()).toBe(true)

      await wrapper.setProps({
        envelopeState: 'ready',
        revisionChanged: true,
        parties: makeQueueParties({ 1: { state: 'ready' } }),
      })
      expect(wrapper.find('[data-testid="revision-changed-banner"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="start-attempt-1"]').exists()).toBe(false)
    })

    it('renders safe /work/vault link only when complete and hides broken /files/signing/safe link', async () => {
      const wrapper = mount(SigningQueue, {
        props: {
          envelopeRef: ENV_1,
          envelopeState: 'complete',
          vaultDeepLink: '/files/signing/safe',
          parties: makeQueueParties({ 1: { state: 'confirmed' }, 2: { state: 'confirmed' } }),
        },
      })
      expect(wrapper.find('[data-testid="vault-deep-link"]').exists()).toBe(false)

      await wrapper.setProps({ vaultDeepLink: '/work/vault?artifactId=art-1' })
      const link = wrapper.find('[data-testid="vault-deep-link"]')
      expect(link.exists()).toBe(true)
      expect(link.attributes('href')).toBe('/work/vault?artifactId=art-1')

      await wrapper.setProps({ envelopeState: 'pending' })
      expect(wrapper.find('[data-testid="vault-deep-link"]').exists()).toBe(false)
    })

    it('repeats party name, file and version before emitting startAttempt when requirePartyConfirmation is true', async () => {
      const wrapper = mount(SigningQueue, {
        props: {
          envelopeRef: ENV_1,
          envelopeState: 'ready',
          documentTitle: 'Договор услуг №77',
          revisionLabel: 'rev-3',
          requirePartyConfirmation: true,
          parties: makeQueueParties(),
        },
      })

      await wrapper.find('[data-testid="start-attempt-1"]').trigger('click')
      expect(wrapper.emitted('startAttempt')).toBeUndefined()
      const panel = wrapper.find('[data-testid="party-confirm-panel"]')
      expect(panel.exists()).toBe(true)
      expect(panel.text()).toContain('Представитель компании')
      expect(panel.text()).toContain('Договор услуг №77')
      expect(panel.text()).toContain('rev-3')

      await wrapper.find('[data-testid="party-confirm-submit"]').trigger('click')
      expect(wrapper.emitted('startAttempt')?.[0]).toEqual([PARTY_1])
    })
  })

  describe('SignatureScreen', () => {
    it('runs honestly in mock/demo mode with zero fetch calls and links to /work/vault', async () => {
      const fetchSpy = vi.spyOn(globalThis, 'fetch')
      const wrapper = mount(SignatureScreen)
      await flushPromises()

      expect(fetchSpy).not.toHaveBeenCalled()
      expect(wrapper.find('[data-testid="signing-demo-banner"]').exists()).toBe(true)

      const vaultNav = wrapper.find('[data-testid="signature-vault-nav-link"]')
      expect(vaultNav.exists()).toBe(true)
      expect(vaultNav.attributes('href')).toContain('/work/vault')
      expect(vaultNav.attributes('href')).not.toContain('/files/signing/safe')

      await wrapper.find('[data-testid="open-contract-wizard"]').trigger('click')
      await wrapper.find('[data-testid="wizard-test-confirm"]').setValue(true)
      await wrapper.find('[data-testid="wizard-submit"]').trigger('click')
      await flushPromises()

      expect(fetchSpy).not.toHaveBeenCalled()
      expect(wrapper.find('[data-testid="signing-demo-notice"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="envelope-state"]').text()).toBe('pending')
      expect(wrapper.find('[data-testid="envelope-state"]').text()).not.toBe('complete')
    })

    it('fails closed on 403 clearing registry, queue, wizard, and vault navigation', async () => {
      setApiMode('live', 'https://api.example.test')
      vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce(
        jsonResponse({ detail: 'Forbidden' }, 403),
      )

      const wrapper = mount(SignatureScreen)
      await flushPromises()

      expect(wrapper.find('[data-testid="signing-forbidden-banner"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="signing-registry-table"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="open-contract-wizard"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="signature-vault-nav-link"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="signing-queue"]').exists()).toBe(false)
    })

    it('preserves wizard inputs on 409, 422, and network error, reusing Idempotency-Key on retry', async () => {
      setApiMode('live', 'https://api.example.test')
      const seenKeys: string[] = []
      const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init) => {
        const url = String(input)
        if (url.includes('/envelopes?')) {
          return jsonResponse({
            items: [
              {
                id: ENV_1,
                subjectType: 'contract',
                subjectId: ENV_1,
                state: 'ready',
                legalEntityRef: ENTITY_1,
                registrationScopeId: ENTITY_1,
                series: 'CONTRACT',
                year: 2026,
                registrationNumber: 104,
                registeredAt: '2026-12-20T10:00:00Z',
                version: 1,
                createdAt: '2026-12-20T09:00:00Z',
              },
            ],
            nextCursor: null,
            count: 1,
          })
        }
        if (url.endsWith(`/envelopes/${ENV_1}`) && (!init?.method || init.method === 'GET')) {
          return jsonResponse({
            envelopeRef: ENV_1,
            state: 'ready',
            version: 1,
            legalEntityRef: ENTITY_1,
            subjectRef: { kind: 'contract', id: ENV_1 },
            sourceRef: { nodeId: ENV_1, revisionKind: 'file', revisionId: ENV_1 },
            parties: makeQueueParties(),
            allowedActions: ['send'],
            documentTitle: 'Договор поставки №104',
            counterpartyName: 'ООО Контрагент',
            legalEntityName: 'ООО Ромашка',
            revisionLabel: 'rev-1',
          })
        }
        if (url.endsWith(`/envelopes/${ENV_1}/attempts`)) {
          seenKeys.push(getHeader(init, 'Idempotency-Key') ?? '')
          if (seenKeys.length === 1) {
            throw new TypeError('Failed to fetch')
          }
          if (seenKeys.length === 2) {
            return jsonResponse({ detail: 'Version conflict' }, 409)
          }
          return jsonResponse(
            {
              attemptRef: ATTEMPT_1,
              operationId: ATTEMPT_1,
              state: 'queued',
              environment: 'simulator',
              statusUrl: `/api/v1/processes/signing/attempts/${ATTEMPT_1}`,
            },
            202,
          )
        }
        return jsonResponse({}, 404)
      })

      const wrapper = mount(SignatureScreen)
      await flushPromises()

      await wrapper.find('[data-testid="open-contract-wizard"]').trigger('click')
      const titleInput = wrapper.find('[data-testid="wizard-input-title"]')
      await titleInput.setValue('Сохранённое название договора')
      await wrapper.find('[data-testid="wizard-test-confirm"]').setValue(true)

      // 1st attempt: network error
      await wrapper.find('[data-testid="wizard-submit"]').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-testid="contract-wizard"]').exists()).toBe(true)
      expect((titleInput.element as HTMLInputElement).value).toBe('Сохранённое название договора')
      expect(wrapper.find('[data-testid="wizard-error-banner"]').text()).toContain('Ошибка сети')

      // 2nd attempt: 409 conflict, must reuse same Idempotency-Key and still preserve input
      await wrapper.find('[data-testid="wizard-submit"]').trigger('click')
      await flushPromises()
      expect(seenKeys[0]).toBeTruthy()
      expect(seenKeys[1]).toBe(seenKeys[0])
      expect(wrapper.find('[data-testid="contract-wizard"]').exists()).toBe(true)
      expect((titleInput.element as HTMLInputElement).value).toBe('Сохранённое название договора')
      expect(wrapper.find('[data-testid="wizard-error-banner"]').text()).toContain('409')

      // 3rd attempt: 202 queued
      await wrapper.find('[data-testid="wizard-submit"]').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-testid="contract-wizard"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="envelope-state"]').text()).toBe('pending')
      expect(wrapper.find('[data-testid="attempt-state-1"]').text()).toContain('queued')
      expect(fetchMock).toHaveBeenCalled()
    })

    it('isolates data and ignores stale responses on queryScope switch', async () => {
      setApiMode('live', 'https://api.example.test')
      const session = useSessionStore()
      let resolveFirst!: (res: Response) => void

      vi.spyOn(globalThis, 'fetch').mockImplementation((input, init) => {
        const companyHeader = getHeader(init, 'FlexCrm-Company-Id')
        if (companyHeader === COMPANY_A && String(input).includes('/envelopes?')) {
          return new Promise<Response>((resolve) => {
            resolveFirst = resolve
          })
        }
        if (companyHeader === COMPANY_B && String(input).includes('/envelopes?')) {
          return Promise.resolve(
            jsonResponse({
              items: [
                {
                  id: '0193f1a0-0000-7000-8000-000000003333',
                  subjectType: 'contract',
                  subjectId: '0193f1a0-0000-7000-8000-000000003333',
                  state: 'ready',
                  legalEntityRef: ENTITY_1,
                  registrationScopeId: ENTITY_1,
                  series: 'AGREEMENT',
                  year: 2026,
                  registrationNumber: 77,
                  registeredAt: '2026-12-21T10:00:00Z',
                  version: 1,
                  createdAt: '2026-12-21T09:00:00Z',
                },
              ],
              nextCursor: null,
              count: 1,
            }),
          )
        }
        return Promise.resolve(
          jsonResponse({
            envelopeRef: '0193f1a0-0000-7000-8000-000000003333',
            state: 'ready',
            version: 1,
            legalEntityRef: ENTITY_1,
            subjectRef: { kind: 'contract', id: '0193f1a0-0000-7000-8000-000000003333' },
            sourceRef: { nodeId: ENV_1, revisionKind: 'file', revisionId: ENV_1 },
            parties: makeQueueParties(),
            allowedActions: ['send'],
          }),
        )
      })

      const wrapper = mount(SignatureScreen)
      await nextTick()

      // Switch company before COMPANY_A response arrives
      session.activeCompanyId = COMPANY_B
      await flushPromises()

      expect(wrapper.find('[data-testid="registry-row-0193f1a0-0000-7000-8000-000000003333"]').exists()).toBe(true)

      // Late COMPANY_A response must be discarded
      resolveFirst(
        jsonResponse({
          items: [
            {
              id: '0193f1a0-0000-7000-8000-000000009999',
              subjectType: 'contract',
              subjectId: '0193f1a0-0000-7000-8000-000000009999',
              state: 'ready',
              legalEntityRef: ENTITY_1,
              registrationScopeId: ENTITY_1,
              series: 'STALE',
              year: 2026,
              registrationNumber: 1,
              registeredAt: '2026-12-01T10:00:00Z',
              version: 1,
              createdAt: '2026-12-01T09:00:00Z',
            },
          ],
          nextCursor: null,
          count: 1,
        }),
      )
      await flushPromises()

      expect(wrapper.find('[data-testid="registry-row-0193f1a0-0000-7000-8000-000000009999"]').exists()).toBe(false)
      expect(wrapper.find('[data-testid="registry-row-0193f1a0-0000-7000-8000-000000003333"]').exists()).toBe(true)
    })
  })

  describe('RegisterSettings', () => {
    it('scopes persisted columns by companyId, actorId, and viewFormat', async () => {
      const wrapper = mount(RegisterSettings, {
        props: {
          companyId: COMPANY_A,
          actorId: ACTOR_1,
          viewFormat: 'expanded',
          open: true,
        },
      })

      await wrapper.find('[data-testid="register-col-legalEntityRef"]').setValue(true)
      const storedKey = `flexcrm:signing-register:cols:${COMPANY_A}:${ACTOR_1}:expanded`
      expect(JSON.parse(window.localStorage.getItem(storedKey) ?? '[]')).toContain('legalEntityRef')

      await wrapper.setProps({ companyId: COMPANY_B })
      const otherKey = `flexcrm:signing-register:cols:${COMPANY_B}:${ACTOR_1}:expanded`
      expect(window.localStorage.getItem(otherKey)).toBeNull()
    })
  })
})
