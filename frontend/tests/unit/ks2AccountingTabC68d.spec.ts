import { mount, flushPromises } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'
import Ks2AccountingTab, {
  KS2_ACCOUNTING_PLACEMENT_CODE,
  clearKs2AccountingTabState,
  computeKs2RevisionComparison,
  reconcileKs2ReceiptsForRevision,
  sanitizeKs2FoundationRoute,
  type Ks2AccountingLookupPort,
  type Ks2AccountingLookupResponse,
  type Ks2ConfirmedRevisionView,
  type Ks2PackageReceiptV2Record,
  type Ks2PlacementGateState,
} from '~/features/aifina/Ks2AccountingTab.vue'
import { useSessionStore } from '~/stores/session.store'

const ACCOUNT_U = '0195a000-0000-7000-8000-000000000001'
const COMPANY_A = '0195a000-0000-7000-8000-000000000002'
const COMPANY_B = '0195a000-0000-7000-8000-000000000099'
const TENANT_ORG = 'org_01JNE94K3M2N5P6Q7R8S9T0V1W'
const SITE_ID = '0195a000-0000-7000-8000-000000000010'
const ESTIMATE_ID = '0195a000-0000-7000-8000-000000000011'
const CONTRACT_ID = '0195a000-abcd-7ef0-8abc-def012345678'
const ACT_REV1 = '0195a000-0000-7000-8000-000000000201'
const ACT_REV2 = '0195a000-0000-7000-8000-000000000202'
const ACT_REV3 = '0195a000-0000-7000-8000-000000000203'
const ROLE_ACCT = 'aifina.chief_accountant'
const ROLE_VIEWER = 'sales.viewer'
const BASIS_REV2 = '6c3c707c5048505eb5d10e545ea75068ab35d9380179e2fefe73b367fc930261'
const BASIS_REV3 = '1111111111111111111111111111111111111111111111111111111111111111'
const DIGEST_REV2 = 'f562a4433ca2f9d3db8c68333d7e9b62143142486ce7ba06072c023d5733ab6b'
const DIGEST_REV3 = '2222222222222222222222222222222222222222222222222222222222222222'

function setupSession(companyId = COMPANY_A, roleId = ROLE_ACCT, policyEpoch = 7) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = {
    id: '0195a000-0000-7000-8000-000000000777',
    email: 'acct@example.test',
    fullName: 'Chief Accountant',
    avatarUrl: null,
    locale: 'ru-RU',
    timezone: 'Europe/Moscow',
  }
  session.activeAccountId = ACCOUNT_U
  session.activeCompanyId = companyId
  session.activeRoleId = roleId
  session.policyEpoch = policyEpoch
  session.sessionEpoch = 1
  session.contextEpoch = 1
  session.hydrated = true
  return { pinia, session }
}

function makeGate(overrides: Partial<Ks2PlacementGateState> = {}): Ks2PlacementGateState {
  return {
    featureEnabled: true,
    placementEnabled: true,
    hasAppSeat: true,
    hasCapability: true,
    permissionsVersion: 'policy-epoch-7',
    f1ReadOnlyProfile: false,
    ...overrides,
  }
}

function makeConfirmedRevision(
  overrides: Partial<Ks2ConfirmedRevisionView> = {},
): Ks2ConfirmedRevisionView {
  return {
    ks2ActId: ACT_REV2,
    accountId: ACCOUNT_U,
    companyId: COMPANY_A,
    siteId: SITE_ID,
    estimateId: ESTIMATE_ID,
    actNumber: 'KS2-2026-001',
    revisionNo: 2,
    status: 'accepted_final',
    isHistoricalRevision: false,
    republishFinalizationAllowed: false,
    eventType: 'core.finance.document_ready.v1',
    eventSchemaVersion: 1,
    documentKind: 'ks2_act',
    supersedesKs2Id: ACT_REV1,
    supersedesEntityRef: `urn:flex:entity:construction.ks2_act:${ACT_REV1}`,
    predecessorAccessible: true,
    predecessorRevisionNo: 1,
    predecessorStatus: 'superseded',
    documentJcsSha256: DIGEST_REV2,
    financeOperationId: '0195a000-0000-7000-8000-000000000302',
    placementCode: KS2_ACCOUNTING_PLACEMENT_CODE,
    permissionsVersion: 'policy-epoch-7',
    effectsCreated: 0,
    returnEntityRef: `construction.ks2_act:${ACT_REV2}`,
    ...overrides,
  }
}

function makeReceipt(
  overrides: {
    ks2ActId?: string
    companyId?: string
    revisionNo?: number
    basisKeySha256?: string
    inboundChannel?: 'ks_package_command' | 'finance_document_event' | 'ui_tab_read'
    mode?: 'create' | 'reconcile_only' | 'read_only'
    state?: 'accepted' | 'pending' | 'conflict' | 'not_received'
    idempotencyReplayed?: boolean
    effectsCreated?: 0 | 1
    cmdReceiptId?: string | null
    targetDocId?: string | null
    netMinor?: string
    grossMinor?: string
    currency?: string
    documentJcsSha256?: string
  } = {},
): Ks2PackageReceiptV2Record {
  const ks2ActId = overrides.ks2ActId ?? ACT_REV2
  const revisionNo = overrides.revisionNo ?? 2
  const basisKeySha256 = overrides.basisKeySha256 ?? BASIS_REV2
  const currency = overrides.currency ?? 'RUB'
  const netMinor = overrides.netMinor ?? '1000000000'
  const grossMinor = overrides.grossMinor ?? '1220000000'
  return {
    schemaVersion: '2.0',
    basis: {
      installationId: 'inst-cloud-01',
      environment: 'cloud',
      accountId: ACCOUNT_U,
      companyId: overrides.companyId ?? COMPANY_A,
      tenantOrgId: TENANT_ORG,
      externalSystem: 'FLEXCRM',
      contractUuid: CONTRACT_ID,
      stageNumber: 1,
      sourceKind: 'construction.ks2_act',
      ks2ActId,
      revisionNo,
      primaryKind: 'ks2_act',
    },
    basisKeySha256,
    correlation: {
      siteId: SITE_ID,
      estimateId: ESTIMATE_ID,
      actNumber: 'KS2-2026-001',
      supersedesKs2Id: revisionNo >= 2 ? ACT_REV1 : null,
      accountingDirection: 'receivable_sale',
      acceptanceKind: 'BILATERAL',
      acceptedOn: '2026-10-15',
      smeta421Digest: 'ab'.repeat(32),
      edoEnvelopeRef: `edo-691-rev${revisionNo}`,
      finalizationKey: `ks2-finalize:${ks2ActId}:rev${revisionNo}`,
      outboxIdempotencyKey: 'ae'.repeat(32),
      documentJcsSha256: overrides.documentJcsSha256 ?? DIGEST_REV2,
      ks2TotalGross: { minor: grossMinor, currency },
      ks2Vat: { minor: '220000000', currency },
      acceptedNet: { minor: netMinor, currency },
      retainageGuarantee: { minor: '61000000', currency },
    },
    delivery: {
      singleRecipient: 'aifina.construction.ks_package_writer',
      designatedChannel: 'ks_package_command',
      inboundChannel: overrides.inboundChannel ?? 'ks_package_command',
      mode: overrides.mode ?? 'create',
      operationId: '0195a000-0000-7000-8000-000000000302',
      attemptKey: 'e7'.repeat(32),
      eventId: overrides.inboundChannel === 'finance_document_event' ? '0195a000-0000-7000-8000-000000000402' : null,
      idempotencyHeaderKey: `ks2-pkg-${ks2ActId}-rev${revisionNo}`,
      aifinaCommandKey: 'seams.construction.ks_package.apply',
    },
    receipt: {
      state: overrides.state ?? 'accepted',
      ks2ActId,
      revisionNo,
      basisKeySha256,
      targetDocId: overrides.targetDocId === undefined ? 'doc_01JNE94K3M2N5P6Q7R8S9T0V22' : overrides.targetDocId,
      cmdReceiptId: overrides.cmdReceiptId === undefined ? 'rcp_01JNE94K3M2N5P6Q7R8S9T0V22' : overrides.cmdReceiptId,
      postingJournalId: 'jrn_01JNE94K3M2N5P6Q7R8S9T0V22',
      retentionId: 'ret_01JNE94K3M2N5P6Q7R8S9T0V22',
      idempotencyReplayed: overrides.idempotencyReplayed ?? false,
      permissionsVersion: 'policy-epoch-7',
      acceptedNet: { minor: netMinor, currency },
      ks2Vat: { minor: '220000000', currency },
      retainageGuarantee: { minor: '61000000', currency },
      payableKs3: { minor: '939000000', currency },
      effectsCreated: overrides.effectsCreated ?? 1,
    },
  }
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

describe('C68d: Ks2AccountingTab revision separation, receipt dedup and Z311 revocation', () => {
  afterEach(() => {
    clearKs2AccountingTabState()
    document.body.innerHTML = ''
    vi.restoreAllMocks()
  })

  it('Z308: deduplicates simultaneous event and manual command replay to 1 basis, 1 receipt and 0 tab writes', async () => {
    const { pinia } = setupSession()
    const rev2Command = makeReceipt({
      inboundChannel: 'ks_package_command',
      mode: 'create',
      state: 'accepted',
      effectsCreated: 1,
    })
    const rev2EventReplay = makeReceipt({
      inboundChannel: 'finance_document_event',
      mode: 'reconcile_only',
      state: 'accepted',
      idempotencyReplayed: true,
      effectsCreated: 0,
    })
    const rev2CmdReplay = makeReceipt({
      inboundChannel: 'ks_package_command',
      mode: 'reconcile_only',
      state: 'accepted',
      idempotencyReplayed: true,
      effectsCreated: 0,
    })

    // Pure helper assertion
    const summary = reconcileKs2ReceiptsForRevision([rev2EventReplay, rev2Command, rev2CmdReplay], {
      ks2ActId: ACT_REV2,
      revisionNo: 2,
      companyId: COMPANY_A,
    })
    expect(summary.status).toBe('accepted')
    expect(summary.verifiedBasisCount).toBe(1)
    expect(summary.receiptCount).toBe(1)
    expect(summary.collapsedReplays).toBe(2)
    expect(summary.uiTabEffectsCreated).toBe(0)

    // Stubbed backend/source lookup port
    const lookupPort: Ks2AccountingLookupPort = {
      readRevision: vi.fn(async () => ({
        revision: makeConfirmedRevision(),
        receipts: [rev2EventReplay, rev2Command, rev2CmdReplay],
        foundationLinks: [
          {
            entityRef: `construction.ks2_act:${ACT_REV1}`,
            label: 'Предшественник (ред. 1)',
            targetRoute: `/construction/ks2-acts/${ACT_REV1}`,
            targetDocId: 'doc_01JNE94K3M2N5P6Q7R8S9T0V21',
          },
        ],
      })),
    }

    const wrapper = mount(Ks2AccountingTab, {
      attachTo: document.body,
      global: { plugins: [pinia] },
      props: {
        actTitle: 'Акт K',
        revisions: [
          { ks2ActId: ACT_REV2, revisionNo: 2, label: 'Редакция 2' },
          { ks2ActId: ACT_REV3, revisionNo: 3, label: 'Редакция 3' },
        ],
        initialRevisionNo: 2,
        placementGate: makeGate(),
        lookupPort,
      },
    })
    await flushPromises()

    const panel = wrapper.get('[data-testid="ks2-revision-panel"]')
    expect(panel.attributes('data-basis-count')).toBe('1')
    expect(panel.attributes('data-receipt-count')).toBe('1')
    expect(panel.attributes('data-receipt-status')).toBe('accepted')
    expect(wrapper.get('[data-testid="ks2-readonly-badge"]').text()).toContain('0 записей')
    expect(wrapper.get('[data-testid="ks2-receipt-summary"]').text()).toContain('Свёрнуто повторов: 2')
    expect(wrapper.get('[data-testid="ks2-receipt-summary"]').text()).toContain('Записей из вкладки: 0')
    expect(wrapper.get('[data-testid="ks2-cmd-receipt-id"]').text()).toContain('rcp_01JNE94K3M2N5P6Q7R8S9T0V22')

    wrapper.unmount()
  })

  it('Z308: delayed response for revision 2 NEVER replaces revision 3, and return restores focus on selected act', async () => {
    const { pinia } = setupSession()
    const rev2Deferred = deferred<Ks2AccountingLookupResponse>()
    const rev3Deferred = deferred<Ks2AccountingLookupResponse>()
    const signals: Record<number, AbortSignal> = {}

    const lookupPort: Ks2AccountingLookupPort = {
      readRevision: vi.fn((req, signal) => {
        signals[req.revisionNo] = signal
        if (req.revisionNo === 2) return rev2Deferred.promise
        return rev3Deferred.promise
      }),
    }

    const onOpenDocument = vi.fn()
    const wrapper = mount(Ks2AccountingTab, {
      attachTo: document.body,
      global: { plugins: [pinia] },
      props: {
        actTitle: 'Акт K',
        revisions: [
          { ks2ActId: ACT_REV2, revisionNo: 2, label: 'Редакция 2' },
          { ks2ActId: ACT_REV3, revisionNo: 3, label: 'Редакция 3' },
        ],
        initialRevisionNo: 2,
        placementGate: makeGate(),
        lookupPort,
        onOpenDocument,
      },
    })
    await nextTick()

    // Select revision 3 BEFORE revision 2 resolves.
    await wrapper.get('[data-testid="ks2-revision-btn-3"]').trigger('click')
    expect(signals[2]?.aborted).toBe(true)

    // Resolve revision 3 with its own pending stage and diff vs revision 2.
    rev3Deferred.resolve({
      revision: makeConfirmedRevision({
        ks2ActId: ACT_REV3,
        revisionNo: 3,
        status: 'pending_review',
        supersedesKs2Id: ACT_REV2,
        supersedesEntityRef: `urn:flex:entity:construction.ks2_act:${ACT_REV2}`,
        predecessorAccessible: true,
        predecessorRevisionNo: 2,
        predecessorStatus: 'accepted_final',
        documentJcsSha256: DIGEST_REV3,
        returnEntityRef: `construction.ks2_act:${ACT_REV3}`,
      }),
      receipts: [
        makeReceipt({
          ks2ActId: ACT_REV3,
          revisionNo: 3,
          basisKeySha256: BASIS_REV3,
          state: 'pending',
          cmdReceiptId: null,
          targetDocId: null,
          netMinor: '1150000000',
          grossMinor: '1370000000',
          documentJcsSha256: DIGEST_REV3,
          effectsCreated: 0,
        }),
      ],
      predecessorRevision: makeConfirmedRevision(),
      predecessorReceipt: makeReceipt(),
      foundationLinks: [
        {
          entityRef: `construction.ks2_act:${ACT_REV2}`,
          label: 'Основание ред. 2',
          targetRoute: `/construction/ks2-acts/${ACT_REV2}`,
          targetDocId: 'doc_01JNE94K3M2N5P6Q7R8S9T0V22',
        },
        {
          entityRef: 'bad:xss',
          label: 'Blocked XSS',
          targetRoute: 'javascript:alert(1)',
          targetDocId: null,
        },
      ],
    })
    await flushPromises()

    // Now resolve stale revision 2 late — MUST be strictly ignored.
    rev2Deferred.resolve({
      revision: makeConfirmedRevision(),
      receipts: [makeReceipt()],
    })
    await flushPromises()

    const panel = wrapper.get('[data-testid="ks2-revision-panel"]')
    expect(panel.attributes('data-revision-no')).toBe('3')
    expect(panel.attributes('data-act-id')).toBe(ACT_REV3)
    expect(panel.attributes('data-stage')).toBe('pending_review')
    expect(panel.attributes('data-receipt-status')).toBe('pending')
    expect(wrapper.get('[data-testid="ks2-comparison-text"]').text()).toContain('Отличие от редакции 2 (accepted_final)')
    expect(wrapper.get('[data-testid="ks2-comparison-text"]').text()).toContain('Δ нетто: 1500000.00 RUB')
    expect(wrapper.find('[data-testid="ks2-open-foundation-bad:xss"]').exists()).toBe(false)

    // Navigate to authorized foundation document and return -> focus restored on selected revision button.
    await wrapper.get(`[data-testid="ks2-open-foundation-construction.ks2_act:${ACT_REV2}"]`).trigger('click')
    expect(onOpenDocument).toHaveBeenCalledTimes(1)
    await wrapper.get('[data-testid="ks2-return-from-doc-btn"]').trigger('click')
    await nextTick()
    expect(document.activeElement).toBe(wrapper.get('[data-testid="ks2-revision-btn-3"]').element)

    wrapper.unmount()
  })

  it('Z308: blocks cross-revision response overwrite and hides inaccessible predecessor details', () => {
    const cross = reconcileKs2ReceiptsForRevision(
      [makeReceipt({ ks2ActId: ACT_REV2, revisionNo: 2 })],
      { ks2ActId: ACT_REV3, revisionNo: 3, companyId: COMPANY_A },
    )
    expect(cross.status).toBe('invalid_cross_revision')
    expect(cross.verifiedBasisCount).toBe(0)
    expect(cross.receiptCount).toBe(0)

    const diffHidden = computeKs2RevisionComparison(
      makeConfirmedRevision({
        revisionNo: 3,
        supersedesKs2Id: ACT_REV2,
        predecessorAccessible: false,
        predecessorRevisionNo: 2,
        predecessorStatus: 'accepted_final',
      }),
      null,
      makeConfirmedRevision(),
      makeReceipt(),
    )
    expect(diffHidden.hasPredecessor).toBe(true)
    expect(diffHidden.accessible).toBe(false)
    expect(diffHidden.predecessorStatus).toBeNull()
    expect(diffHidden.predecessorRevisionNo).toBeNull()

    expect(sanitizeKs2FoundationRoute('javascript:alert(1)')).toBeNull()
    expect(sanitizeKs2FoundationRoute('https://evil.example/doc')).toBeNull()
    expect(sanitizeKs2FoundationRoute('/construction/ks2-acts/../secret')).toBeNull()
    expect(sanitizeKs2FoundationRoute(`/construction/ks2-acts/${ACT_REV2}`)).toBe(`/construction/ks2-acts/${ACT_REV2}`)
  })

  it('Z308: rejects mismatched server revision response (409) and does not auto-substitute disappeared act (404)', async () => {
    const { pinia } = setupSession()
    let mode: 'mismatch' | 'not_found' = 'mismatch'
    const lookupPort: Ks2AccountingLookupPort = {
      readRevision: vi.fn(async () => {
        if (mode === 'mismatch') {
          return {
            revision: makeConfirmedRevision({ ks2ActId: ACT_REV2, revisionNo: 2 }),
            receipts: [],
          }
        }
        const err = new Error('KS-2 act not found') as Error & { status: number; code: string }
        err.status = 404
        err.code = 'construction.ks2_not_found'
        throw err
      }),
    }

    const wrapper = mount(Ks2AccountingTab, {
      global: { plugins: [pinia] },
      props: {
        revisions: [{ ks2ActId: ACT_REV3, revisionNo: 3, label: 'Редакция 3' }],
        initialRevisionNo: 3,
        placementGate: makeGate(),
        lookupPort,
      },
    })
    await flushPromises()
    expect(wrapper.get('[data-testid="ks2-tab-error"]').attributes('data-http-status')).toBe('409')
    expect(wrapper.get('[data-testid="ks2-tab-error"]').attributes('data-error-code')).toBe('construction.ks2_revision_mismatch')
    expect(wrapper.find('[data-testid="ks2-revision-panel"]').exists()).toBe(false)

    mode = 'not_found'
    await wrapper.get('[data-testid="ks2-retry-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="ks2-tab-error"]').attributes('data-http-status')).toBe('404')
    expect(wrapper.get('[data-testid="ks2-tab-error"]').attributes('data-error-code')).toBe('construction.ks2_not_found')
    expect(wrapper.find('[data-testid="ks2-revision-panel"]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('Z311: revocation of feature, placement, seat, capability, company switch, or role mid-flight closes request and clears history', async () => {
    const cases: Array<{ label: string; mutate: (gate: Ks2PlacementGateState, session: ReturnType<typeof useSessionStore>) => void; expectedCode: string }> = [
      { label: 'feature removed', mutate: (g) => { g.featureEnabled = false }, expectedCode: 'entitlements.tariff_feature_disabled' },
      { label: 'placement disabled', mutate: (g) => { g.placementEnabled = false }, expectedCode: 'vertical_host.placement_disabled' },
      { label: 'seat revoked', mutate: (g) => { g.hasAppSeat = false }, expectedCode: 'entitlements.app_seat_required' },
      { label: 'capability removed', mutate: (g) => { g.hasCapability = false }, expectedCode: 'access.missing_capability' },
      { label: 'f1 read-only closed', mutate: (g) => { g.f1ReadOnlyProfile = true }, expectedCode: 'aifina.placement_closed_in_f1' },
      { label: 'company switched to disabled', mutate: (g, s) => { s.activeCompanyId = COMPANY_B; g.disabledPlacementsByCompany = { [COMPANY_B]: [KS2_ACCOUNTING_PLACEMENT_CODE] } }, expectedCode: 'vertical_host.placement_disabled' },
      { label: 'role revoked', mutate: (g, s) => { s.activeRoleId = ROLE_VIEWER; g.hasCapability = false }, expectedCode: 'access.missing_capability' },
    ]

    for (const testCase of cases) {
      const { pinia, session } = setupSession()
      const gate = reactive(makeGate())
      const inflight = deferred<Ks2AccountingLookupResponse>()
      let capturedSignal: AbortSignal | null = null
      const onReturnToParent = vi.fn()

      const lookupPort: Ks2AccountingLookupPort = {
        readRevision: vi.fn((_req, signal) => {
          capturedSignal = signal
          return inflight.promise
        }),
      }

      const wrapper = mount(Ks2AccountingTab, {
        global: { plugins: [pinia] },
        props: {
          revisions: [{ ks2ActId: ACT_REV2, revisionNo: 2 }],
          initialRevisionNo: 2,
          placementGate: gate,
          lookupPort,
          onReturnToParent,
        },
      })
      await nextTick()

      // Revoke while response is delayed
      testCase.mutate(gate, session)
      await nextTick()
      expect(capturedSignal?.aborted).toBe(true)

      // Late delivery must NOT reopen the panel
      inflight.resolve({ revision: makeConfirmedRevision(), receipts: [makeReceipt()] })
      await flushPromises()

      const denied = wrapper.get('[data-testid="ks2-tab-denied"]')
      expect(denied.attributes('data-error-code'), testCase.label).toBe(testCase.expectedCode)
      expect(denied.attributes('data-effects-created')).toBe('0')
      expect(wrapper.find('[data-testid="ks2-history-cleared"]').exists()).toBe(true)
      expect(wrapper.find('[data-testid="ks2-revision-panel"]').exists()).toBe(false)

      await wrapper.get('[data-testid="ks2-return-parent-btn"]').trigger('click')
      expect(onReturnToParent).toHaveBeenCalledTimes(1)
      wrapper.unmount()
    }
  })

  it('Z311: disabling one placement does not affect another instance, and re-admission refreshes selected placement', async () => {
    const { pinia } = setupSession()
    const gateA = reactive(makeGate())
    const gateB = reactive(makeGate())
    const lookupA = vi.fn(async () => ({ revision: makeConfirmedRevision(), receipts: [makeReceipt()] }))
    const lookupB = vi.fn(async () => ({ revision: makeConfirmedRevision(), receipts: [makeReceipt()] }))

    const wrapperA = mount(Ks2AccountingTab, {
      global: { plugins: [pinia] },
      props: {
        revisions: [{ ks2ActId: ACT_REV2, revisionNo: 2 }],
        placementGate: gateA,
        lookupPort: { readRevision: lookupA },
      },
    })
    const wrapperB = mount(Ks2AccountingTab, {
      global: { plugins: [pinia] },
      props: {
        revisions: [{ ks2ActId: ACT_REV2, revisionNo: 2 }],
        placementGate: gateB,
        lookupPort: { readRevision: lookupB },
      },
    })
    await flushPromises()

    gateA.placementEnabled = false
    await flushPromises()
    expect(wrapperA.find('[data-testid="ks2-tab-denied"]').exists()).toBe(true)
    expect(wrapperB.find('[data-testid="ks2-revision-panel"]').exists()).toBe(true)

    // Re-admit A -> specifically re-reads selected revision
    gateA.placementEnabled = true
    await flushPromises()
    expect(wrapperA.find('[data-testid="ks2-revision-panel"]').exists()).toBe(true)
    expect(lookupA).toHaveBeenCalledTimes(2)

    wrapperA.unmount()
    wrapperB.unmount()
  })

  it('Z311: 403 and 503 after entry plus pageshow persisted scrub history cleanly', async () => {
    const { pinia } = setupSession()
    let calls = 0
    const lookupPort: Ks2AccountingLookupPort = {
      readRevision: vi.fn(async () => {
        calls++
        if (calls === 1) return { revision: makeConfirmedRevision(), receipts: [makeReceipt()] }
        if (calls === 2) {
          const err = new Error('Temporary outage') as Error & { status: number; code: string }
          err.status = 503
          err.code = 'service.unavailable'
          throw err
        }
        const err = new Error('Forbidden') as Error & { status: number; code: string; permissionsVersion: string }
        err.status = 403
        err.code = 'access.revoked'
        err.permissionsVersion = 'policy-epoch-8'
        throw err
      }),
    }

    const wrapper = mount(Ks2AccountingTab, {
      global: { plugins: [pinia] },
      props: {
        revisions: [{ ks2ActId: ACT_REV2, revisionNo: 2 }],
        placementGate: makeGate(),
        lookupPort,
      },
    })
    await flushPromises()
    expect(wrapper.find('[data-testid="ks2-revision-panel"]').exists()).toBe(true)

    // Refresh hits 503
    await wrapper.get('[data-testid="ks2-refresh-btn"]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="ks2-tab-error"]').attributes('data-http-status')).toBe('503')

    // bfcache pageshow triggers scrub + re-read -> hits 403 with updated permissionsVersion
    const ev = new Event('pageshow') as PageTransitionEvent
    Object.defineProperty(ev, 'persisted', { value: true })
    window.dispatchEvent(ev)
    await flushPromises()

    const denied = wrapper.get('[data-testid="ks2-tab-denied"]')
    expect(denied.attributes('data-error-code')).toBe('access.revoked')
    expect(denied.attributes('data-permissions-version')).toBe('policy-epoch-8')
    expect(wrapper.find('[data-testid="ks2-history-cleared"]').exists()).toBe(true)
    wrapper.unmount()
  })
})
