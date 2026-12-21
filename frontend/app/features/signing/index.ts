import { defineAsyncComponent } from 'vue'

export { default as VaultScreen } from './VaultScreen.vue'
export const loadRevisionSheet = () => import('./RevisionSheet.vue')
export const RevisionSheet = defineAsyncComponent(loadRevisionSheet)
export type { SigningArtifactDetail } from './RevisionSheet.vue'
