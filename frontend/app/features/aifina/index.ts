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
  BALANCE_WIDGET_ENTITY_TYPE,
  BALANCE_WIDGET_MIN_TARIFF_FEATURE,
  BALANCE_WIDGET_PLACEMENT_CODE,
  BALANCE_WIDGET_REQUIRED_APP_SLOT,
  BALANCE_WIDGET_REQUIRED_CAPABILITY,
  BALANCE_WIDGET_TIMEOUT_MS,
  clearCounterpartyBalanceCache,
  evaluateBalanceWidgetGate,
  formatBalanceMinor,
  sanitizeBalanceWidgetDeepLink,
  sumCurrencyBreakdownMinor,
  type CounterpartyBalanceGateState,
  type CounterpartyBalanceReadPort,
  type CounterpartyBalanceReadRequest,
  type CounterpartyBalanceSnapshot,
  type CounterpartyBreakdownItem,
  type CounterpartyCurrencyBalance,
} from './CounterpartyBalanceWidget.vue'

export { default as CounterpartyBalanceWidget } from './CounterpartyBalanceWidget.vue'

export {
  RECONCILIATION_CONTRACT_VERSION,
  RECONCILIATION_ENTITY_TYPE,
  RECONCILIATION_MIN_TARIFF_FEATURE,
  RECONCILIATION_NO_COUNTERPARTY_MESSAGE,
  RECONCILIATION_PLACEMENT_CODE,
  RECONCILIATION_REQUIRED_APP_SLOT,
  RECONCILIATION_REQUIRED_CAPABILITY,
  RECONCILIATION_ROLLBACK_TO,
  RECONCILIATION_SETTINGS_CAPABILITY,
  RECONCILIATION_SIGN_RULE,
  clearCompanyReconciliationState,
  evaluateReconciliationGate,
  formatReconciliationDiffMinor,
  formatReconciliationMinor,
  sanitizeReconciliationBasisRoute,
  sanitizeReconciliationDeepLink,
  type PersistedReconciliationViewState,
  type ReconciliationComparisonPayload,
  type ReconciliationDiscrepancyRow,
  type ReconciliationGateState,
  type ReconciliationMoney,
  type ReconciliationPeriodOption,
  type ReconciliationReadPort,
  type ReconciliationReadRequest,
  type ReconciliationSourceDescriptor,
} from './CompanyReconciliationTab.vue'

export { default as CompanyReconciliationTab } from './CompanyReconciliationTab.vue'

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
  CONNECTION_STATUS_ALLOWED_ACTION,
  CONNECTION_STATUS_CONTRACT_VERSION,
  CONNECTION_STATUS_FORBIDDEN_SECRET_KEYS,
  CONNECTION_STATUS_MIN_TARIFF_FEATURE,
  CONNECTION_STATUS_PLACEMENT_CODE,
  CONNECTION_STATUS_READ_PATH,
  CONNECTION_STATUS_REQUIRED_APP_SLOT,
  CONNECTION_STATUS_REQUIRED_CAPABILITY,
  CONNECTION_STATUS_RETURN_PARENT,
  CONNECTION_STATUS_SLOT,
  clearConnectionSettingsPanelState,
  evaluateConnectionStatusGate,
  findForbiddenSecretKey,
  formatAgeSeconds,
  formatConnectionWarning,
  sanitizeConnectionDeepLink,
  sanitizeConnectionReturnParent,
  validateConnectionStatusPayload,
  type ConnectionOutcomeCheckContext,
  type ConnectionStatusApiProbe,
  type ConnectionStatusGateState,
  type ConnectionStatusIntentItem,
  type ConnectionStatusIntentsSummary,
  type ConnectionStatusPair,
  type ConnectionStatusPayload,
  type ConnectionStatusReadPort,
  type ConnectionStatusReadRequest,
  type ConnectionStatusReconciliation,
  type ConnectionStatusSeat,
  type PersistedConnectionStatusViewState,
} from './ConnectionSettingsPanel.vue'

export { default as ConnectionSettingsPanel } from './ConnectionSettingsPanel.vue'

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
