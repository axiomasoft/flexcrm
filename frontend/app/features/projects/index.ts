import { defineAsyncComponent } from 'vue'

export const ProjectList = defineAsyncComponent(() => import('./ProjectList.vue'))
export const loadProjectPanel = () => import('./ProjectPanel.vue')
