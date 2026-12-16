import { defineAsyncComponent } from 'vue'

export const AuthScreen = defineAsyncComponent(() => import('./screens/login/AuthScreen.vue'))
export const RegistrationForm = defineAsyncComponent(
  () => import('./screens/registration/RegistrationForm.vue'),
)
