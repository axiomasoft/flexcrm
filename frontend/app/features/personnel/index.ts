import { defineAsyncComponent } from 'vue'

export { default as PersonnelInbox } from './PersonnelInbox.vue'
export const loadPersonnelWizard = () => import('./PersonnelWizard.vue')
export const PersonnelWizard = defineAsyncComponent(loadPersonnelWizard)
export type { PersonnelCaseItem } from './PersonnelInbox.vue'
