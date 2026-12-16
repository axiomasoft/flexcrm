import { defineAsyncComponent } from 'vue'

export const TaskBoard = defineAsyncComponent(() => import('./TaskBoard.vue'))
export const loadTaskPanel = () => import('./TaskPanel.vue')
