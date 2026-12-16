import { defineNuxtPlugin } from '#app'
import { QueryClient, VueQueryPlugin } from '@tanstack/vue-query'
import { setQueryClientInstance } from '~/core/api/clientSingleton'

export default defineNuxtPlugin((nuxtApp) => {
  const queryClient = new QueryClient({
    defaultOptions: {
      queries: {
        staleTime: 30_000,
        retry: 1,
        refetchOnWindowFocus: false,
      },
    },
  })

  setQueryClientInstance(queryClient)
  nuxtApp.vueApp.use(VueQueryPlugin, { queryClient })

  return {
    provide: {
      queryClient,
    },
  }
})
