import { defineAsyncComponent } from 'vue'

export { default as VaultScreen } from './VaultScreen.vue'
export { default as ContractWizard } from './ContractWizard.vue'
export { default as SigningQueue } from './SigningQueue.vue'
export { default as RegisterSettings } from './RegisterSettings.vue'
export const loadRevisionSheet = () => import('./RevisionSheet.vue')
export const RevisionSheet = defineAsyncComponent(loadRevisionSheet)
export type { SigningArtifactDetail } from './RevisionSheet.vue'
export type { SigningPartyDraft, ContractWizardProps } from './ContractWizard.vue'
export type { SigningQueueParty, SigningQueueProps } from './SigningQueue.vue'
export type { RegisterSettingsProps, RegisterColumnId, SigningRegisterViewFormat } from './RegisterSettings.vue'
