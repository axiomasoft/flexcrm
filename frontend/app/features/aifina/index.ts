import { defineAsyncComponent } from 'vue'
import type { F1HostModuleShape } from './f1HostContract'

export const AifinaVerticalScreen = defineAsyncComponent(() => import('./AifinaVerticalScreen.vue'))

export async function loadF1HostModule(): Promise<F1HostModuleShape> {
  return import('@aifina/f1-host')
}

export {
  F1_ADAPTER_UNSUPPORTED_ERROR_CODE,
  F1_ENABLED_PLACEMENTS,
  F1_FORBIDDEN_COMMAND_NAMES,
  F1_HOST_ADAPTER_VERSION,
  F1_MANIFEST_SCHEMA_VERSION,
  F1_STANDALONE_ENTRY_PATH,
  F1_SUPPORTED_VERSIONS,
  F1_TRANSPORT_VERSION,
  F1_UI_SCHEMA_VERSION,
  createFailClosedF1Transport,
  getF1HostTransport,
  getF1ServerVersions,
  registerF1HostTransport,
  registerF1ServerVersions,
  resolveSafeStandaloneEntryUrl,
  validateF1HostModule,
  validateF1HostVersions,
  type F1EnabledPlacement,
  type F1HostModuleShape,
  type F1HostVersionTuple,
  type F1ReadTransportPort,
  type F1VersionCheckResult,
} from './f1HostContract'

export {
  KS2_ACCOUNTING_PLACEMENT_CODE,
  KS2_ENTITY_TYPE,
  KS2_MIN_TARIFF_FEATURE,
  KS2_RECEIPT_SCHEMA_VERSION,
  KS2_REQUIRED_APP_SLOT,
  KS2_REQUIRED_CAPABILITY,
  clearKs2AccountingTabState,
  computeKs2RevisionComparison,
  evaluateKs2PlacementGate,
  formatKs2WireMoney,
  reconcileKs2ReceiptsForRevision,
  sanitizeKs2FoundationRoute,
  type Ks2AccountingLookupPort,
  type Ks2AccountingLookupRequest,
  type Ks2AccountingLookupResponse,
  type Ks2ConfirmedRevisionView,
  type Ks2FoundationDocumentLink,
  type Ks2PackageReceiptV2Record,
  type Ks2PlacementGateState,
  type Ks2RevisionComparison,
  type Ks2RevisionOption,
  type Ks2WireMoney,
  type PersistedKs2TabState,
  type ReconciledKs2ReceiptSummary,
} from './Ks2AccountingTab.vue'

export { default as Ks2AccountingTab } from './Ks2AccountingTab.vue'

export {
  F1_ALLOWED_LIST_FALLBACK_ROUTE,
  F1_ALLOWED_READ_OPERATIONS,
  createF1ReadActionHost,
  createTransportBackedReadHandler,
  defaultF1ReadActionHost,
  type F1AllowedReadOperation,
  type F1OrdinaryReadRequest,
  type F1OrdinaryReadResponse,
  type F1ReadActionHandler,
  type F1ReadActionHost,
  type F1ReadDispatchOptions,
  type F1ReadRegistrationOptions,
  type F1ReadRejectReason,
} from './f1ReadActionReceiver'
