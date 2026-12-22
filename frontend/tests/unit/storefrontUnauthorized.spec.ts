import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h } from 'vue'
import { createMemoryHistory, createRouter, type Router } from 'vue-router'
import { afterEach, expect, it, vi } from 'vitest'
import { getApiClient } from '~/core/api/clientSingleton'
import { useAuthFlow } from '~/features/auth/screens/login/useAuthFlow'
import installRuntime from '~/plugins/01.runtime-config.client'
import { useSessionStore } from '~/stores/session.store'

let router: Router
vi.mock('#app', () => ({
  defineNuxtPlugin: (setup: unknown) => setup,
  useRouter: () => router,
  navigateTo: (target: string) => router.push(target),
}))

afterEach(() => {
  vi.unstubAllGlobals()
  document.cookie = 'XSRF-TOKEN=; Max-Age=0; Path=/'
})

it.each(['GET', 'POST'])('returns to storefront after a live transport %s 401 without replaying orders', async method => {
  vi.stubGlobal('localStorage', { getItem: () => null, length: 0 })
  const pinia = createPinia()
  setActivePinia(pinia)
  router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:pathMatch(.*)*', component: { render: () => h('div') } }],
  })
  await router.push('/storefront?redirect=//example.org')
  document.cookie = 'XSRF-TOKEN=csrf; Path=/'
  const accounts = [{ account_id: 'a', display_name: 'A', slug: 'a', last_company_id: 'c' }]
  const orders: string[] = []
  vi.stubGlobal('fetch', async (url: string, init: RequestInit) => {
    switch (url) {
      case '/runtime-config.json': return Response.json({ apiMode: 'live' })
      case '/api/v1/storefront/orders':
        orders.push(init.method!)
        return Response.json({ status: 401 }, { status: 401 })
      case '/api/v1/auth/login': return Response.json({ identity_id: 'user', accounts })
      case '/api/v1/auth/switch-account':
        return Response.json({ account_id: 'a', company_id: 'c', assertion: 'token', expires_in: 60 })
      case '/api/v1/auth/me':
        return Response.json({ identity_id: 'user', account_id: 'a', company_id: 'c', active_role_id: 'r' })
      case '/api/v1/auth/accounts': return Response.json({ accounts })
      default: throw new Error(url)
    }
  })
  await installRuntime({} as Parameters<typeof installRuntime>[0])
  const session = useSessionStore()
  await session.login({ email: 'user@flexcrm.ru', password: 'secret', device_name: 'test' })
  const api = getApiClient().storefront!
  const request = method === 'GET'
    ? api.history()
    : api.place({ billing_cycle: 'monthly', lines: [{ seats: 1 }] }, 'order-key')
  await expect(request).rejects.toMatchObject({ name: 'AbortError' })
  await flushPromises()
  expect(session.isAuthenticated).toBe(false)
  expect(router.currentRoute.value.path).toBe('/login')
  expect(router.currentRoute.value.query).toEqual({ redirect: '/storefront' })

  const login = mount(defineComponent({
    setup: useAuthFlow,
    render: () => h('div'),
  }), { global: { plugins: [pinia, router] } })
  await login.vm.submitLogin('user@flexcrm.ru', 'secret')
  expect(session.isAuthenticated).toBe(true)
  expect(router.currentRoute.value.fullPath).toBe('/storefront')
  expect(orders).toEqual([method])
  login.unmount()
})
