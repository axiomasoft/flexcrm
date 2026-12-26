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
