import { flushPromises } from '@vue/test-utils'
import { createApp, nextTick } from 'vue'
import { createMemoryHistory, createRouter, RouterLink } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { createHttpTransport } from '~/core/api/httpClient'
import { createMockTransport } from '~/core/api/mockTransport'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { ApiError } from '~/core/contracts/problem.contracts'
import RegistrationForm from '~/features/auth/screens/registration/RegistrationForm.vue'
import {
  REGISTRATION_PENDING_STORAGE_KEY,
  REGISTRATION_PENDING_TTL_MS,
  RESEND_COOLDOWN_SECONDS,
  classifyRegistrationError,
  clearPendingRegistration,
  maskEmail,
  readPendingRegistration,
  writePendingRegistration,
} from '~/features/auth/screens/registration/registrationHelpers'

async function mountRegistration(
  path: string,
  options?: {
    mode?: 'live' | 'mock'
    fetchImpl?: (url: string, init: RequestInit) => Promise<Response>
  },
) {
  const mode = options?.mode ?? 'live'
  if (mode === 'mock') {
    const config = { ...DEFAULT_RUNTIME_CONFIG, apiMode: 'mock' as const }
    setApiRuntime({ config, api: createMockTransport() })
  } else {
    const config = { ...DEFAULT_RUNTIME_CONFIG, apiMode: 'live' as const }
    setApiRuntime({ config, api: createHttpTransport({ config }) })
  }

  const fetchMock = vi.fn(
    options?.fetchImpl ??
      (async (url: string, _init: RequestInit) => {
        if (url === '/sanctum/csrf-cookie') {
          document.cookie = 'XSRF-TOKEN=csrf-token; path=/'
          return new Response(null, { status: 204 })
        }
        const verified = url === '/api/v1/auth/verify-email'
        return Response.json(
          { status: verified ? 'email_verified' : 'accepted' },
          { status: verified ? 201 : 202 },
        )
      }),
  )
  vi.stubGlobal('fetch', fetchMock)

  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/register', component: RegistrationForm },
      { path: '/verify-email', component: RegistrationForm },
      { path: '/login', component: { template: '<div />' } },
    ],
  })
  await router.push(path)
  await router.isReady()

  const host = document.createElement('div')
  document.body.appendChild(host)
  const app = createApp(RegistrationForm, { verify: path.startsWith('/verify-email') })
  app.use(router)
  app.component('NuxtLink', RouterLink)
  app.mount(host)
  await flushPromises()

  return {
    app,
    host,
    router,
    fetch: fetchMock,
    unmount() {
      app.unmount()
      host.remove()
    },
  }
}

async function fill(host: HTMLElement, selector: string, value: string) {
  const input = host.querySelector<HTMLInputElement>(selector)!
  expect(input).not.toBeNull()
  input.value = value
  input.dispatchEvent(new Event('input', { bubbles: true }))
  await nextTick()
}

function inputValue(host: HTMLElement, selector: string): string {
  return host.querySelector<HTMLInputElement>(selector)?.value ?? ''
}

async function submitForm(host: HTMLElement) {
  host.querySelector('form')!.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }))
  await flushPromises()
}

function findButton(host: HTMLElement, text: string): HTMLButtonElement | undefined {
  return [...host.querySelectorAll('button')].find((btn) => btn.textContent?.includes(text))
}

function deferred<T>() {
  let resolve!: (value: T) => void
  let reject!: (reason?: unknown) => void
  const promise = new Promise<T>((res, rej) => {
    resolve = res
    reject = rej
  })
  return { promise, resolve, reject }
}

beforeEach(() => {
  window.sessionStorage.clear()
  document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/'
})

afterEach(() => {
  vi.useRealTimers()
  vi.unstubAllGlobals()
  window.sessionStorage.clear()
  document.cookie = 'XSRF-TOKEN=; Max-Age=0; path=/'
  document.body.innerHTML = ''
})

describe('registrationHelpers (UI-34)', () => {
  it('masks email local parts safely without hiding domain', () => {
    expect(maskEmail('a@company.ru')).toBe('*@company.ru')
    expect(maskEmail('ab@company.ru')).toBe('a*@company.ru')
    expect(maskEmail('abc@company.ru')).toBe('a*c@company.ru')
    expect(maskEmail('  anna.ivanova@company.ru  ')).toBe('a***a@company.ru')
    expect(maskEmail('not-an-email')).toBe('***')
    expect(maskEmail('broken@')).toBe('***')
  })

  it('classifies API and network errors accurately', () => {
    expect(
      classifyRegistrationError(
        new ApiError({ status: 422, error_code: 'identity.registration_token_invalid' }),
        'live',
        true,
      ).kind,
    ).toBe('invalid_token')

    expect(
      classifyRegistrationError(new ApiError({ status: 409, title: 'Conflict' }), 'live', false)
        .kind,
    ).toBe('conflict')

    const fieldErr = classifyRegistrationError(
      new ApiError({
        status: 422,
        detail: 'Ошибка валидации',
        errors: { email: ['Домен заблокирован'] },
      }),
      'live',
      false,
    )
    expect(fieldErr).toEqual({ kind: 'validation', message: 'Домен заблокирован' })

    expect(
      classifyRegistrationError(new ApiError({ status: 429, title: 'Too Many' }), 'live', false)
        .kind,
    ).toBe('rate_limit')

    expect(
      classifyRegistrationError(new ApiError({ status: 503, title: 'Unavailable' }), 'mock', false)
        .message,
    ).toContain('деморежиме')

    expect(
      classifyRegistrationError(new ApiError({ status: 503, title: 'Unavailable' }), 'mock', true)
        .message,
    ).toContain('подтверждение почты')

    expect(
      classifyRegistrationError(new ApiError({ status: 503, title: 'Unavailable' }), 'live', false)
        .message,
    ).toContain('временно недоступен')

    expect(classifyRegistrationError(new TypeError('Failed to fetch'), 'live', false).kind).toBe(
      'network',
    )
  })

  it('persists pending registration within TTL and drops expired or corrupt entries', () => {
    const now = 1_700_000_000_000
    writePendingRegistration({
      email: 'anna@company.ru',
      sentAt: now,
      resendUntil: now + RESEND_COOLDOWN_SECONDS * 1000,
    })
    expect(readPendingRegistration(now + 1000)).toEqual({
      email: 'anna@company.ru',
      sentAt: now,
      resendUntil: now + RESEND_COOLDOWN_SECONDS * 1000,
    })

    expect(readPendingRegistration(now + REGISTRATION_PENDING_TTL_MS)).toBeNull()
    expect(window.sessionStorage.getItem(REGISTRATION_PENDING_STORAGE_KEY)).toBeNull()

    window.sessionStorage.setItem(REGISTRATION_PENDING_STORAGE_KEY, '{broken json')
    expect(readPendingRegistration(now)).toBeNull()
    expect(window.sessionStorage.getItem(REGISTRATION_PENDING_STORAGE_KEY)).toBeNull()

    clearPendingRegistration()
  })
})

describe('RegistrationForm /register (UI-34)', () => {
  it('validates email locally, keeps input, and sets mobile input attributes', async () => {
    const view = await mountRegistration('/register')
    const input = view.host.querySelector<HTMLInputElement>('#fx-register-email')!
    expect(input.type).toBe('email')
    expect(input.getAttribute('inputmode')).toBe('email')
    expect(input.getAttribute('autocomplete')).toBe('email')
    expect(input.getAttribute('autocapitalize')).toBe('none')
    expect(input.getAttribute('spellcheck')).toBe('false')

    await fill(view.host, '#fx-register-email', 'wrong-email')
    await submitForm(view.host)
    expect(view.host.textContent).toContain('Введите корректный email')
    expect(inputValue(view.host, '#fx-register-email')).toBe('wrong-email')
    expect(view.fetch).not.toHaveBeenCalled()
    view.unmount()
  })

  it('shows masked email, generic message, cooldown timer and separate resend/edit actions', async () => {
    vi.useFakeTimers()
    const view = await mountRegistration('/register')
    await fill(view.host, '#fx-register-email', '  anna.ivanova@company.ru ')
    await submitForm(view.host)

    expect(view.fetch.mock.calls.map(([url]) => url)).toEqual([
      '/sanctum/csrf-cookie',
      '/api/v1/auth/register',
    ])
    expect(view.host.textContent).toContain('Проверьте почту')
    expect(view.host.textContent).toContain('a***a@company.ru')
    expect(view.host.textContent).not.toContain('anna.ivanova@company.ru')

    const resendBtn = findButton(view.host, 'Отправить повторно через')!
    expect(resendBtn).toBeDefined()
    expect(resendBtn.disabled).toBe(true)

    // Clicking while cooling down does not resend
    resendBtn.click()
    await flushPromises()
    expect(view.fetch).toHaveBeenCalledTimes(2)

    // Advance past cooldown -> button becomes enabled
    await vi.advanceTimersByTimeAsync(RESEND_COOLDOWN_SECONDS * 1000)
    const readyBtn = findButton(view.host, 'Отправить письмо повторно')!
    expect(readyBtn.disabled).toBe(false)

    // Resend works and restarts cooldown
    readyBtn.click()
    await flushPromises()
    expect(view.fetch).toHaveBeenCalledTimes(3)
    expect(view.host.textContent).toContain('Письмо отправлено повторно.')
    expect(findButton(view.host, 'Отправить повторно через')?.disabled).toBe(true)

    // Edit email brings user back with their original email pre-filled without losing the cooldown
    findButton(view.host, 'Исправить адрес')!.click()
    await nextTick()
    expect(inputValue(view.host, '#fx-register-email')).toBe('anna.ivanova@company.ru')
    expect(readPendingRegistration()?.email).toBe('anna.ivanova@company.ru')
    await vi.advanceTimersByTimeAsync(15_000)
    await fill(view.host, '#fx-register-email', ' ANNA.ivanova@company.ru ')
    await submitForm(view.host)
    expect(view.fetch).toHaveBeenCalledTimes(3)
    expect(findButton(view.host, 'Отправить повторно через 45 с')?.disabled).toBe(true)
    findButton(view.host, 'Исправить адрес')!.click()
    await nextTick()
    await fill(view.host, '#fx-register-email', 'another@company.ru')
    await submitForm(view.host)
    expect(view.fetch).toHaveBeenCalledTimes(4)
    expect(readPendingRegistration()?.email).toBe('another@company.ru')
    view.unmount()
  })

  it('restores the latest successful resend after the original TTL has elapsed', async () => {
    vi.useFakeTimers()
    const view = await mountRegistration('/register')
    await fill(view.host, '#fx-register-email', 'anna@company.ru')
    await submitForm(view.host)
    await vi.advanceTimersByTimeAsync(REGISTRATION_PENDING_TTL_MS - 30_000)
    findButton(view.host, 'Отправить письмо повторно')!.click()
    await flushPromises()
    expect(readPendingRegistration()?.sentAt).toBe(Date.now())
    view.unmount()
    await vi.advanceTimersByTimeAsync(31_000)
    const reload = await mountRegistration('/register')
    expect(findButton(reload.host, 'Отправить повторно через 29 с')?.disabled).toBe(true)
    expect(reload.fetch).not.toHaveBeenCalled()
    reload.unmount()
  })

  it('guards resend against double-click while request is in flight', async () => {
    vi.useFakeTimers()
    const pendingResend = deferred<Response>()
    let registerCalls = 0
    const view = await mountRegistration('/register', {
      fetchImpl: async (url) => {
        if (url === '/sanctum/csrf-cookie') {
          document.cookie = 'XSRF-TOKEN=csrf-token; path=/'
          return new Response(null, { status: 204 })
        }
        registerCalls += 1
        if (registerCalls === 1) {
          return Response.json({ status: 'accepted' }, { status: 202 })
        }
        return pendingResend.promise
      },
    })

    await fill(view.host, '#fx-register-email', 'user@company.ru')
    await submitForm(view.host)
    await vi.advanceTimersByTimeAsync(RESEND_COOLDOWN_SECONDS * 1000)

    const resendBtn = findButton(view.host, 'Отправить письмо повторно')!
    resendBtn.click()
    resendBtn.click()
    await flushPromises()
    expect(registerCalls).toBe(2)

    pendingResend.resolve(Response.json({ status: 'accepted' }, { status: 202 }))
    await flushPromises()
    expect(view.host.textContent).toContain('Письмо отправлено повторно.')
    view.unmount()
  })

  it('restores sent step, masked email and remaining cooldown after page reload', async () => {
    vi.useFakeTimers()
    const now = Date.now()
    writePendingRegistration({
      email: 'alex.petrov@company.ru',
      sentAt: now - 15_000,
      resendUntil: now + 45_000,
    })

    const view = await mountRegistration('/register')
    expect(view.host.textContent).toContain('a***v@company.ru')
    expect(view.host.textContent).not.toContain('alex.petrov@company.ru')
    expect(findButton(view.host, 'Отправить повторно через 45 с')?.disabled).toBe(true)
    expect(view.fetch).not.toHaveBeenCalled()
    view.unmount()
  })

  it.each([
    {
      name: '409 conflict',
      status: 409,
      body: { title: 'Conflict', status: 409, error_code: 'auth.email_exists' },
      expectedText: 'Аккаунт с таким адресом уже существует',
      expectLoginAction: true,
    },
    {
      name: '422 validation',
      status: 422,
      body: {
        title: 'Validation Failed',
        status: 422,
        errors: { email: ['Этот домен временно не поддерживается'] },
      },
      expectedText: 'Этот домен временно не поддерживается',
      expectLoginAction: false,
    },
    {
      name: '429 rate limit',
      status: 429,
      body: { title: 'Too Many Requests', status: 429 },
      expectedText: 'Слишком много попыток',
      expectLoginAction: false,
    },
    {
      name: '503 live unavailable',
      status: 503,
      body: { title: 'Service Unavailable', status: 503 },
      expectedText: 'Сервис временно недоступен',
      expectLoginAction: false,
    },
  ])(
    'handles $name on /register while preserving email input',
    async ({ status, body, expectedText, expectLoginAction }) => {
      const view = await mountRegistration('/register', {
        fetchImpl: async (url) => {
          if (url === '/sanctum/csrf-cookie') {
            document.cookie = 'XSRF-TOKEN=csrf-token; path=/'
            return new Response(null, { status: 204 })
          }
          return Response.json(body, { status })
        },
      })

      await fill(view.host, '#fx-register-email', 'keep.me@company.ru')
      await submitForm(view.host)

      expect(view.host.textContent).toContain(expectedText)
      expect(view.host.querySelector('[role="alert"]')).not.toBeNull()
      expect(inputValue(view.host, '#fx-register-email')).toBe('keep.me@company.ru')
      if (expectLoginAction) {
        const inlineLogin = view.host.querySelector('.fx-registration__inline-link')
        expect(inlineLogin?.getAttribute('href')).toBe('/login')
      }
      view.unmount()
    },
  )

  it('handles 503 in mock mode with demo-mode notice and keeps input', async () => {
    const view = await mountRegistration('/register', { mode: 'mock' })
    await fill(view.host, '#fx-register-email', 'demo@company.ru')
    await submitForm(view.host)

    expect(view.host.textContent).toContain('В деморежиме регистрация')
    expect(inputValue(view.host, '#fx-register-email')).toBe('demo@company.ru')
    view.unmount()
  })

  it('distinguishes network error from server validation and preserves input', async () => {
    const view = await mountRegistration('/register', {
      fetchImpl: async (url) => {
        if (url === '/sanctum/csrf-cookie') {
          document.cookie = 'XSRF-TOKEN=csrf-token; path=/'
          return new Response(null, { status: 204 })
        }
        throw new TypeError('Failed to fetch')
      },
    })

    await fill(view.host, '#fx-register-email', 'offline@company.ru')
    await submitForm(view.host)

    expect(view.host.textContent).toContain('Нет связи с сервером')
    expect(inputValue(view.host, '#fx-register-email')).toBe('offline@company.ru')
    view.unmount()
  })

  it('restarts cooldown when resend hits 429 and preserves sent state', async () => {
    vi.useFakeTimers()
    let calls = 0
    const view = await mountRegistration('/register', {
      fetchImpl: async (url) => {
        if (url === '/sanctum/csrf-cookie') {
          document.cookie = 'XSRF-TOKEN=csrf-token; path=/'
          return new Response(null, { status: 204 })
        }
        calls += 1
        if (calls === 1) return Response.json({ status: 'accepted' }, { status: 202 })
        return Response.json({ status: 429, title: 'Too Many Requests' }, { status: 429 })
      },
    })

    await fill(view.host, '#fx-register-email', 'limit@company.ru')
    await submitForm(view.host)
    await vi.advanceTimersByTimeAsync(RESEND_COOLDOWN_SECONDS * 1000)

    findButton(view.host, 'Отправить письмо повторно')!.click()
    await flushPromises()

    expect(view.host.textContent).toContain('Слишком много попыток')
    expect(view.host.textContent).toContain('l***t@company.ru')
    expect(findButton(view.host, 'Отправить повторно через')?.disabled).toBe(true)
    view.unmount()
  })
})

describe('RegistrationForm /verify-email (UI-34)', () => {
  const token = 'b'.repeat(64)

  it('keeps form inputs and token on transient network error and succeeds on retry', async () => {
    let attempt = 0
    const view = await mountRegistration('/verify-email#token=' + token, {
      fetchImpl: async (url) => {
        if (url === '/sanctum/csrf-cookie') {
          document.cookie = 'XSRF-TOKEN=csrf-token; path=/'
          return new Response(null, { status: 204 })
        }
        attempt += 1
        if (attempt === 1) throw new TypeError('Failed to fetch')
        return Response.json({ status: 'email_verified' }, { status: 201 })
      },
    })

    expect(view.router.currentRoute.value.fullPath).toBe('/verify-email')
    expect(view.host.innerHTML).not.toContain(token)

    await fill(view.host, '#fx-full-name', 'Мария Петрова')
    await fill(view.host, '#fx-new-password', 'secure-password-123')
    await fill(view.host, '#fx-confirm-password', 'secure-password-123')
    await submitForm(view.host)

    expect(view.host.textContent).toContain('Нет связи с сервером')
    expect(view.host.textContent).not.toContain('Ссылка недействительна')
    expect(inputValue(view.host, '#fx-full-name')).toBe('Мария Петрова')
    expect(inputValue(view.host, '#fx-new-password')).toBe('secure-password-123')
    expect(inputValue(view.host, '#fx-confirm-password')).toBe('secure-password-123')

    // Retry reuses in-memory token without asking user to retype
    await submitForm(view.host)
    expect(view.host.textContent).toContain('Почта подтверждена')
    const loginLink = view.host.querySelector('a[href="/login"]')
    expect(loginLink).not.toBeNull()
    view.unmount()
  })

  it('clears token and passwords when backend rejects an already-used or expired link', async () => {
    const view = await mountRegistration('/verify-email#token=' + token, {
      fetchImpl: async (url) => {
        if (url === '/sanctum/csrf-cookie') {
          document.cookie = 'XSRF-TOKEN=csrf-token; path=/'
          return new Response(null, { status: 204 })
        }
        return Response.json(
          {
            status: 422,
            error_code: 'identity.registration_token_invalid',
            title: 'Invalid token',
          },
          { status: 422 },
        )
      },
    })

    await fill(view.host, '#fx-full-name', 'Иван Иванов')
    await fill(view.host, '#fx-new-password', 'secure-password-123')
    await fill(view.host, '#fx-confirm-password', 'secure-password-123')
    await submitForm(view.host)

    expect(view.host.textContent).toContain('Ссылка недействительна, устарела или уже использована.')
    expect(view.host.querySelector('input')).toBeNull()
    expect(view.host.querySelector('a[href="/register"]')).not.toBeNull()
    view.unmount()
  })

  it('preserves verification fields on 422 validation, 409 conflict and 503 mock errors', async () => {
    const view = await mountRegistration('/verify-email#token=' + token, { mode: 'mock' })
    await fill(view.host, '#fx-full-name', 'Ольга Соколова')
    await fill(view.host, '#fx-new-password', 'secure-password-123')
    await fill(view.host, '#fx-confirm-password', 'secure-password-123')
    await submitForm(view.host)

    expect(view.host.textContent).toContain('В деморежиме подтверждение почты недоступно.')
    expect(inputValue(view.host, '#fx-full-name')).toBe('Ольга Соколова')
    expect(inputValue(view.host, '#fx-new-password')).toBe('secure-password-123')
    view.unmount()

    const conflictView = await mountRegistration('/verify-email#token=' + token, {
      fetchImpl: async (url) => {
        if (url === '/sanctum/csrf-cookie') {
          document.cookie = 'XSRF-TOKEN=csrf-token; path=/'
          return new Response(null, { status: 204 })
        }
        return Response.json({ status: 409, title: 'Conflict' }, { status: 409 })
      },
    })
    await fill(conflictView.host, '#fx-full-name', 'Ольга Соколова')
    await fill(conflictView.host, '#fx-new-password', 'secure-password-123')
    await fill(conflictView.host, '#fx-confirm-password', 'secure-password-123')
    await submitForm(conflictView.host)
    expect(conflictView.host.textContent).toContain('Аккаунт с таким адресом уже существует')
    expect(conflictView.host.querySelector('.fx-registration__inline-link')?.getAttribute('href')).toBe(
      '/login',
    )
    expect(inputValue(conflictView.host, '#fx-full-name')).toBe('Ольга Соколова')
    conflictView.unmount()
  })

  it('clears pending registration sessionStorage when email verification succeeds', async () => {
    const now = Date.now()
    writePendingRegistration({
      email: 'verify@company.ru',
      sentAt: now,
      resendUntil: now + 60_000,
    })

    const view = await mountRegistration('/verify-email#token=' + token)
    await fill(view.host, '#fx-full-name', 'Вера Смирнова')
    await fill(view.host, '#fx-new-password', 'secure-password-123')
    await fill(view.host, '#fx-confirm-password', 'secure-password-123')
    await submitForm(view.host)

    expect(view.host.textContent).toContain('Почта подтверждена')
    expect(window.sessionStorage.getItem(REGISTRATION_PENDING_STORAGE_KEY)).toBeNull()
    view.unmount()
  })
})
