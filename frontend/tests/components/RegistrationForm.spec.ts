import { flushPromises } from '@vue/test-utils'
import { createApp, nextTick } from 'vue'
import { createMemoryHistory, createRouter, RouterLink } from 'vue-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import RegistrationForm from '~/features/auth/RegistrationForm.vue'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { createHttpTransport } from '~/core/api/httpClient'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'

async function openForm(path: string) {
  const config = { ...DEFAULT_RUNTIME_CONFIG, apiMode: 'live' as const }
  setApiRuntime({ config, api: createHttpTransport({ config }) })
  const fetch = vi.fn(async (url: string, _init: RequestInit) => {
    if (url === '/sanctum/csrf-cookie') {
      document.cookie = 'XSRF-TOKEN=csrf-token; path=/'
      return new Response(null, { status: 204 })
    }
    const verified = url === '/api/v1/auth/verify-email'
    return Response.json({ status: verified ? 'email_verified' : 'accepted' }, { status: verified ? 201 : 202 })
  })
  vi.stubGlobal('fetch', fetch)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/:page', component: RegistrationForm }],
  })
  await router.push(path)
  const host = document.createElement('div')
  const app = createApp(RegistrationForm, { verify: path.startsWith('/verify-email') })
  app.use(router)
  app.component('NuxtLink', RouterLink)
  app.mount(host)
  await flushPromises()
  return { app, host, router, fetch }
}

async function fill(host: HTMLElement, selector: string, value: string) {
  const input = host.querySelector<HTMLInputElement>(selector)!
  input.value = value
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

async function submit(host: HTMLElement) {
  host.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
  await flushPromises()
}

afterEach(() => {
  document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/'
  vi.unstubAllGlobals()
})

describe('Registration', () => {
  it('submits the email through CSRF and shows a generic result', async () => {
    const { app, host, fetch } = await openForm('/register')
    await fill(host, '#fx-register-email', '  user@example.test ')
    await submit(host)
    expect(fetch.mock.calls.map(([url]) => url)).toEqual(['/sanctum/csrf-cookie', '/api/v1/auth/register'])
    const init = fetch.mock.calls[1]![1]
    expect(new Headers(init.headers).get('X-XSRF-TOKEN')).toBe('csrf-token')
    expect(JSON.parse(String(init.body))).toEqual({ email: 'user@example.test' })
    expect(host.textContent).toContain('Проверьте почту')
    app.unmount()
  })

  it('strips the fragment before submitting a matching password and token exactly once', async () => {
    const token = 'a'.repeat(64)
    const { app, host, router, fetch } = await openForm('/verify-email#token=' + token)
    expect(router.currentRoute.value.fullPath).toBe('/verify-email')
    expect(host.innerHTML).not.toContain(token)
    await fill(host, '#fx-full-name', '  Анна  ')
    await fill(host, '#fx-new-password', 'long-test-password')
    await fill(host, '#fx-confirm-password', 'different')
    await submit(host)
    expect(host.textContent).toContain('Пароли не совпадают')
    expect(fetch).not.toHaveBeenCalled()
    await fill(host, '#fx-confirm-password', 'long-test-password')
    await submit(host)
    await submit(host)
    expect(fetch.mock.calls.map(([url]) => url)).toEqual(['/sanctum/csrf-cookie', '/api/v1/auth/verify-email'])
    const init = fetch.mock.calls[1]![1]
    expect(new Headers(init.headers).get('X-XSRF-TOKEN')).toBe('csrf-token')
    expect(JSON.parse(String(init.body))).toEqual({
      token, full_name: 'Анна', password: 'long-test-password', password_confirmation: 'long-test-password',
    })
    expect(host.textContent).toContain('Почта подтверждена')
    app.unmount()
  })

  it.each(['', '#token=bad', '#token=' + 'a'.repeat(64) + '&token=second'])(
    'rejects malformed or duplicate fragments %s',
    async (hash) => {
      const { app, host, router, fetch } = await openForm('/verify-email' + hash)
      expect(router.currentRoute.value.fullPath).toBe('/verify-email')
      expect(host.textContent).toContain('Ссылка недействительна')
      expect(host.querySelector('input')).toBeNull()
      expect(fetch).not.toHaveBeenCalled()
      app.unmount()
    },
  )
})
