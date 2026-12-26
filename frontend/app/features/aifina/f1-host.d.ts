declare module '@aifina/f1-host' {
  import type { DefineComponent } from 'vue'

  export type F1PlacementCode =
    | 'aifina_main_nav'
    | 'aifina_counterparty_balance_widget'
    | 'aifina_company_reconciliation_tab'
    | 'aifina_deal_postings_tab'
    | 'aifina_ks2_accounting_tab'
    | 'aifina_settings_panel'

  export interface F1HostVersionTuple {
    readonly adapterVersion: string
    readonly manifestSchemaVersion: string
    readonly uiSchemaVersion: string
    readonly transportVersion: string
  }

  export const F1_HOST_ADAPTER_VERSION: string
  export const F1_MANIFEST_SCHEMA_VERSION: string
  export const F1_SUPPORTED_VERSIONS: F1HostVersionTuple
  export const F1_STANDALONE_ENTRY_PATH: string
  export const F1_ENABLED_READ_PLACEMENTS: ReadonlySet<F1PlacementCode>
  export const F1AccountingReadView: DefineComponent<Record<string, unknown>>
  export function loadF1AccountingReadView(): Promise<DefineComponent<Record<string, unknown>>>
}
