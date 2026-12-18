import { defineAsyncComponent } from 'vue'

export const MessengerScreen = defineAsyncComponent(() => import('./MessengerScreen.vue'))
export const loadConversation = () => import('./Conversation.vue').then((module) => module.default)
