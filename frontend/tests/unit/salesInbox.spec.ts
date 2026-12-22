import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { defineComponent, h, nextTick, vaporInteropPlugin } from 'vue'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setApiRuntime } from '~/core/api/clientSingleton'
import { DEFAULT_RUNTIME_CONFIG } from '~/core/config/runtimeConfig'
import { useSessionStore } from '~/stores/session.store'
import SalesScreen from '~/features/sales/SalesScreen.vue'
import {
  formatWaitTime,
  isConversationRestricted,
  extractSalesValidationDetails,
  isSalesNetworkError,
  isSalesUnprocessable,
} from '~/features/sales/ClientPicker.vue'

vi.mock('~/components/ui/FxSheet.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxSheet',
      props: {
        show: Boolean,
        title: String,
        width: [Number, String],
        busy: Boolean,
        variant: String,
        mode: String,
        dirty: Boolean,
      },
      emits: ['close', 'after-leave'],
      setup(props, { slots, emit }) {
        return () =>
          props.show
            ? create(
                'div',
                {
                  role: 'dialog',
                  'aria-label': props.title,
                  class: 'fx-sheet-stub',
                  'data-sheet-variant': props.variant,
                  'data-sheet-mode': props.mode,
                  'data-sheet-dirty': props.dirty ? 'true' : undefined,
                },
                [
                  create('h2', props.title),
                  create(
                    'button',
                    {
                      type: 'button',
                      'data-sheet-close': '',
                      onClick: () => {
                        emit('close')
                        emit('after-leave')
                      },
                    },
                    'Закрыть',
                  ),
                  slots.default?.(),
                ],
              )
            : null
      },
    }),
  }
})

vi.mock('~/components/ui/controls', async () => {
  const actual = await vi.importActual<typeof import('~/components/ui/controls')>(
    '~/components/ui/controls',
  )
  const { defineComponent: def, h: create } = await import('vue')
  const FakeSelect = def({
    name: 'FxSelect',
    inheritAttrs: true,
    props: {
      value: { type: [String, Number, Array], default: null },
      options: { type: Array, default: () => [] },
      placeholder: { type: String, default: '' },
      clearable: Boolean,
      filterable: Boolean,
      loading: Boolean,
      disabled: Boolean,
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () =>
        create(
          'select',
          {
            ...attrs,
            value: props.value ?? '',
            disabled: props.disabled,
            onChange: (event: Event) => {
              const raw = (event.target as HTMLSelectElement).value
              emit('update:value', raw || null)
            },
          },
          [
            create('option', { value: '' }, props.placeholder || '—'),
            ...(props.options as Array<{ label: string; value: string | number }>).map((opt) =>
              create('option', { key: String(opt.value), value: String(opt.value) }, opt.label),
            ),
          ],
        )
    },
  })
  return {
    ...actual,
    FxSelect: FakeSelect,
  }
})

const NuxtLinkStub = defineComponent({
  name: 'NuxtLink',
  props: { to: { type: [String, Object], required: true } },
  setup(props, { slots, attrs }) {
    return () =>
      h(
        'a',
        {
          ...attrs,
          href: typeof props.to === 'string' ? props.to : JSON.stringify(props.to),
        },
        slots.default?.(),
      )
  },
})

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function problemResponse(
  status: number,
  payload: { title?: string; detail?: string; error_code?: string; errors?: Record<string, string[]> },
): Response {
  return new Response(JSON.stringify(payload), {
    status,
    headers: { 'Content-Type': 'application/problem+json' },
  })
}

const REQ_1 = '11111111-1111-4111-8111-111111111111'
const REQ_2 = '22222222-2222-4222-8222-222222222222'
const LEAD_1 = '33333333-3333-4333-8333-333333333333'
const DEAL_1 = '44444444-4444-4444-8444-444444444444'
const CONV_1 = '55555555-5555-4555-8555-555555555555'
const CONV_RESTRICTED = '66666666-6666-4666-8666-666666666666'
const VIEW_1 = '77777777-7777-4777-8777-777777777777'
const CONTACT_1 = '88888888-8888-4888-8888-888888888888'
const COMPANY_1 = '99999999-9999-4999-8999-999999999999'

interface FetchCall {
  method: string
  path: string
  url: URL
  headers: Headers
  body: Record<string, unknown> | null
  signal?: AbortSignal | null
}

type FetchHandler = (call: FetchCall) => Promise<Response> | Response

function setupHarness(initialPath: string, handler: FetchHandler) {
  const pinia = createPinia()
  setActivePinia(pinia)
  const session = useSessionStore()
  session.identity = {
    id: 'user-1',
    name: 'Менеджер',
    email: 'mgr@example.test',
    avatar_url: null,
    locale: 'ru',
    timezone: 'UTC',
  }
  session.activeAccountId = 'acc-1'
  session.activeCompanyId = 'comp-1'
  session.activeRoleId = 'role-mgr'
  session.assertion = 'test-assertion'
  session.assertionExpiresAt = Date.now() + 60 * 60 * 1000
  session.sessionEpoch = 1
  session.contextEpoch = 1

  setApiRuntime({
    api: { mode: 'live' } as never,
    config: { ...DEFAULT_RUNTIME_CONFIG, apiBaseUrl: 'http://localhost' },
  })

  const calls: FetchCall[] = []
  const fetchMock = vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
    const rawUrl = typeof input === 'string' ? input : input instanceof URL ? input.toString() : input.url
    const url = new URL(rawUrl, 'http://localhost')
    if (url.pathname === '/sanctum/csrf-cookie') {
      return new Response(null, { status: 204 })
    }
    const headers = new Headers(init?.headers)
    const body = typeof init?.body === 'string' ? (JSON.parse(init.body) as Record<string, unknown>) : null
    const call: FetchCall = {
      method: (init?.method ?? 'GET').toUpperCase(),
      path: url.pathname,
      url,
      headers,
      body,
      signal: init?.signal ?? null,
    }
    calls.push(call)
    return await handler(call)
  })
  vi.stubGlobal('fetch', fetchMock)

  const history = createMemoryHistory()
  const router = createRouter({
    history,
    routes: [
      { path: '/sales', component: SalesScreen },
      { path: '/messenger/:id', component: { render: () => h('div', { 'data-page': 'messenger' }) } },
    ],
  })

  return {
    pinia,
    session,
    router,
    calls,
    fetchMock,
    async mountScreen() {
      await router.push(initialPath)
      await router.isReady()
      const wrapper = mount(RouterView, {
        global: {
          plugins: [pinia, router, vaporInteropPlugin],
          stubs: { NuxtLink: NuxtLinkStub },
        },
      })
      await flushPromises()
      await nextTick()
      return wrapper
    },
  }
}

function defaultSalesHandler(call: FetchCall): Response {
  if (call.path === `/api/v1/crm/deals/${DEAL_1}`) {
    return jsonResponse({ data: { id: DEAL_1, pipeline_id: 'cccccccc-cccc-4ccc-8ccc-cccccccccccc',
      title: 'Целевая сделка', stage_id: 'stage', version: 1, status: 'open' } })
  }
  if (call.path === '/api/v1/crm/requests' && call.method === 'GET') {
    return jsonResponse({
      data: [
        {
          id: REQ_1,
          pipeline_id: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
          subject: 'Запрос на поставку серверов',
          description: 'Нужны 4 стойки до конца месяца',
          intake_channel: 'webform',
          requester_name: 'Иван Петров',
          requester_company_name: 'ООО «Альфа»',
          estimated_amount_minor: '1500000',
          currency: 'RUB',
          owner_id: 'owner-12345678',
          status: 'new',
          version: 1,
          created_at: new Date(Date.now() - 25 * 60_000).toISOString(),
          conversation_id: CONV_RESTRICTED,
          sourceRef: null,
        },
        {
          id: REQ_2,
          subject: 'Повторное обращение',
          intake_channel: 'email',
          status: 'converted',
          version: 2,
          converted_deal_id: DEAL_1,
          created_at: new Date(Date.now() - 90 * 60_000).toISOString(),
        },
      ],
      meta: { lead_mode: 'enabled', can_manage_lead_mode: false, open_legacy_leads_count: 1 },
    })
  }
  if (call.path === '/api/v1/crm/conversations' && call.method === 'GET') {
    return jsonResponse({
      data: [
        {
          id: CONV_1,
          channel_type: 'telegram',
          chatom_channel_id: 'ch-1',
          status: 'queued',
          unread_count: 3,
          last_message_preview: 'Здравствуйте, хотим КП',
          last_message_at: new Date(Date.now() - 12 * 60_000).toISOString(),
          version: 1,
        },
        {
          id: CONV_RESTRICTED,
          channel_type: 'whatsapp',
          chatom_channel_id: 'ch-secret',
          status: 'open',
          unread_count: 7,
          last_message_preview: 'СЕКРЕТНЫЙ ФРАГМЕНТ НЕЛЬЗЯ ПОКАЗЫВАТЬ',
          can_read_conversation: false,
          visibility: 'restricted',
          version: 1,
        },
      ],
    })
  }
  if (call.path === '/api/v1/crm/leads' && call.method === 'GET') {
    return jsonResponse({
      data: [
        {
          id: LEAD_1,
          title: 'Лид ООО «Бета»',
          estimated_amount_minor: '500000',
          currency: 'RUB',
          owner_id: 'owner-87654321',
          status: 'open',
          version: 1,
          created_at: new Date(Date.now() - 120 * 60_000).toISOString(),
        },
      ],
    })
  }
  if (call.path === '/api/v1/views/saved-views' && call.method === 'GET') {
    return jsonResponse({
      data: [
        {
          id: VIEW_1,
          title: 'Мои горячие',
          entityType: call.url.searchParams.get('entityType') ?? 'sales.request',
          viewType: 'list',
          visibility: 'private',
        },
      ],
    })
  }
  if (call.path === '/api/v1/crm/contacts' && call.method === 'GET') {
    return jsonResponse({
      data: [{ id: CONTACT_1, full_name: 'Иван Петров', primary_email: 'ivan@alpha.ru' }],
    })
  }
  if (call.path === '/api/v1/crm/companies' && call.method === 'GET') {
    return jsonResponse({
      data: [{ id: COMPANY_1, name: 'ООО «Альфа»', inn: '7707083893' }],
    })
  }
  return jsonResponse({ data: [] })
}

beforeEach(() => {
  document.cookie = 'XSRF-TOKEN=test-xsrf'
})

afterEach(() => {
  vi.unstubAllGlobals()
  document.cookie = ''
})

describe('UI-42 helpers', () => {
  it('formats wait time, detects restricted conversations and extracts validation details', () => {
    const now = Date.parse('2026-12-22T12:00:00Z')
    expect(formatWaitTime(null, now)).toBe('—')
    expect(formatWaitTime('2026-12-22T11:59:45Z', now)).toBe('< 1 мин')
    expect(formatWaitTime('2026-12-22T11:45:00Z', now)).toBe('15 мин')
    expect(formatWaitTime('2026-12-22T09:30:00Z', now)).toBe('2 ч 30 мин')
    expect(formatWaitTime('2026-12-20T12:00:00Z', now)).toBe('2 дн')

    expect(isConversationRestricted({ id: '1', status: 'open', version: 1, can_read_conversation: false })).toBe(true)
    expect(isConversationRestricted({ id: '1', status: 'open', version: 1, visibility: 'restricted' })).toBe(true)
    expect(isConversationRestricted({ id: '1', status: 'open', version: 1, snippet_hidden: true })).toBe(true)
    expect(isConversationRestricted({ id: '1', status: 'open', version: 1 })).toBe(false)

    expect(isSalesNetworkError(new TypeError('Failed to fetch'))).toBe(true)
    expect(isSalesUnprocessable({ status: 422 })).toBe(true)
    expect(
      extractSalesValidationDetails({
        problem: { errors: { title: ['Слишком короткое название'] } },
      }),
    ).toEqual(['title: Слишком короткое название'])
  })
})

describe('UI-42 SalesScreen tabs, query preservation and saved views', () => {
  it('preserves workspace, company, view and deal query params while switching tabs and clearing viewId', async () => {
    const ctx = setupHarness(
      `/sales?workspace=acc-1&company=comp-1&tab=requests&view=pipeline&viewId=${VIEW_1}&deal=${DEAL_1}#inbox`,
      (call) => {
        if (call.path === `/api/v1/views/saved-views/${VIEW_1}/execute`) {
          return jsonResponse({
            data: {
              viewId: VIEW_1,
              entityType: 'sales.request',
              viewType: 'list',
              rows: [{ id: REQ_1, subject: 'Из представления', status: 'new', version: 1 }],
              _fls_masked_fields: ['estimated_amount_minor'],
            },
          })
        }
        return defaultSalesHandler(call)
      },
    )
    const wrapper = await ctx.mountScreen()

    expect(wrapper.find('[data-saved-view-scope]').text()).toContain('Обращения')
    expect(wrapper.find('[data-fls-masked-notice]').text()).toContain('estimated_amount_minor')
    expect(wrapper.find('[data-request-row]').text()).toContain('Из представления')

    await wrapper.get('[data-sales-tab="conversations"]').trigger('click')
    await flushPromises()
    expect(ctx.router.currentRoute.value.query).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
      tab: 'conversations',
      view: 'pipeline',
      deal: DEAL_1,
    })
    expect(ctx.router.currentRoute.value.hash).toBe('#inbox')
    expect(wrapper.find('[data-conversations-table]').exists()).toBe(true)
    expect(wrapper.find('[data-saved-views-bar]').exists()).toBe(false)

    await wrapper.get('[data-sales-tab="leads"]').trigger('click')
    await flushPromises()
    expect(ctx.router.currentRoute.value.query).toEqual({
      workspace: 'acc-1',
      company: 'comp-1',
      tab: 'leads',
      view: 'pipeline',
      deal: DEAL_1,
    })
    expect(ctx.calls.some(c => c.url.searchParams.get('entityType') === 'sales.lead')).toBe(true)
    expect(wrapper.find('[data-leads-table]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Лид ООО «Бета»')
    wrapper.unmount()
  })

  it('does not leak conversation fragment for restricted rows and shows converted result link', async () => {
    const ctx = setupHarness(
      '/sales?workspace=acc-1&company=comp-1&tab=conversations&view=list',
      defaultSalesHandler,
    )
    const wrapper = await ctx.mountScreen()

    const visibleRow = wrapper.get(`[data-conversation-row="${CONV_1}"]`)
    expect(visibleRow.text()).toContain('telegram')
    expect(visibleRow.text()).toContain('Здравствуйте, хотим КП')
    expect(visibleRow.find(`[data-messenger-link="${CONV_1}"]`).exists()).toBe(true)

    const restrictedRow = wrapper.get(`[data-conversation-row="${CONV_RESTRICTED}"]`)
    expect(restrictedRow.text()).not.toContain('СЕКРЕТНЫЙ ФРАГМЕНТ')
    expect(restrictedRow.text()).toContain('Содержимое скрыто (нет доступа)')
    expect(restrictedRow.find(`[data-messenger-link="${CONV_RESTRICTED}"]`).exists()).toBe(false)
    expect(restrictedRow.find(`[data-claim-conversation="${CONV_RESTRICTED}"]`).exists()).toBe(false)

    await wrapper.get('[data-sales-tab="requests"]').trigger('click')
    await flushPromises()
    await wrapper.get(`[data-open-converted-request="${REQ_2}"]`).trigger('click')
    await flushPromises()
    expect(ctx.router.currentRoute.value.query).toMatchObject({
      workspace: 'acc-1',
      company: 'comp-1',
      tab: 'deals',
      view: 'list',
      deal: DEAL_1,
    })
    expect(wrapper.get('[data-testid="deal-panel"]').text()).toContain('Целевая сделка')
    wrapper.unmount()
  })

  it('fails closed on 403 for conversations tab and hides stale rows and claim action', async () => {
    let denyConversations = false
    const ctx = setupHarness('/sales?tab=conversations', (call) => {
      if (call.path === '/api/v1/crm/conversations' && denyConversations) {
        return problemResponse(403, {
          title: 'Forbidden',
          detail: 'СЕКРЕТНЫЙ ТЕКСТ ДИАЛОГА',
          error_code: 'authorization_denied',
        })
      }
      return defaultSalesHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    expect(wrapper.find(`[data-conversation-row="${CONV_1}"]`).exists()).toBe(true)
    expect(wrapper.find('[data-claim-next]').exists()).toBe(true)

    denyConversations = true
    await wrapper.get('[data-sales-tab="leads"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-sales-tab="conversations"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-sales-forbidden]').exists()).toBe(true)
    expect(wrapper.text()).not.toContain('СЕКРЕТНЫЙ ТЕКСТ ДИАЛОГА')
    expect(wrapper.find('[data-conversations-table]').exists()).toBe(false)
    expect(wrapper.find('[data-claim-next]').exists()).toBe(false)
    wrapper.unmount()
  })

  it('fails closed on saved view FLS 403 and recovers when cleared', async () => {
    const ctx = setupHarness(`/sales?tab=requests&viewId=${VIEW_1}`, (call) => {
      if (call.path === `/api/v1/views/saved-views/${VIEW_1}/execute`) {
        return problemResponse(403, {
          title: 'FLS forbidden',
          error_code: 'fls_filter_forbidden',
        })
      }
      return defaultSalesHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    expect(wrapper.find('[data-saved-view-fls-alert]').exists()).toBe(true)
    expect(wrapper.find('[data-requests-table]').exists()).toBe(false)

    await wrapper.get('[data-saved-view-clear]').trigger('click')
    await flushPromises()

    expect(ctx.router.currentRoute.value.query.viewId).toBeUndefined()
    expect(wrapper.find('[data-saved-view-fls-alert]').exists()).toBe(false)
    expect(wrapper.find('[data-requests-table]').exists()).toBe(true)
    wrapper.unmount()
  })
})

describe('UI-42 QualificationSheet outcomes and error recovery', () => {
  it('shows source history, restricted conversation notice, planned links and converts lead to deal', async () => {
    let convertBody: Record<string, unknown> | null = null
    const ctx = setupHarness('/sales?tab=requests&workspace=acc-1&company=comp-1', (call) => {
      if (call.path.endsWith(`/leads/${LEAD_1}`)) return jsonResponse({ data: {
        id: LEAD_1, title: 'Лид', pipeline_id: 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', status: 'open', version: 1,
      } })
      if (call.path.endsWith(`/leads/${LEAD_1}/convert`)) return jsonResponse({ data: {
        entity_type: 'deal', entity_id: DEAL_1, source_version: 2,
      } })
      if (call.path === `/api/v1/crm/requests/${REQ_1}/convert` && call.method === 'POST') {
        convertBody = call.body
        return jsonResponse({
          data: { entity_type: 'lead', entity_id: LEAD_1, source_version: 2 },
        })
      }
      return defaultSalesHandler(call)
    })
    const wrapper = await ctx.mountScreen()

    await wrapper.get(`[data-qualify-request="${REQ_1}"]`).trigger('click')
    await flushPromises()

    const sheet = wrapper.get('[data-qualification-sheet]')
    expect(sheet.attributes('data-qualification-path')).toBe('via_lead')
    expect(wrapper.find('.fx-sheet-stub').attributes('data-sheet-variant')).toBe('panel')
    expect(sheet.find('[data-qualification-back]').exists()).toBe(true)
    expect(sheet.find('[data-conversation-restricted]').exists()).toBe(true)
    expect(sheet.find('[data-qualification-planned-links]').text()).toContain('Обращение → Лид')

    await sheet.get('[data-qualification-submit]').trigger('click')
    await flushPromises()

    expect(convertBody).not.toHaveProperty('pipeline_id')
    expect(convertBody).toMatchObject({ version: 1, title: 'Запрос на поставку серверов' })
    expect(sheet.find('[data-qualification-success]').text()).toContain(LEAD_1)
    await sheet.get('[data-open-created-result]').trigger('click')
    await flushPromises()
    expect(ctx.router.currentRoute.value.query.tab).toBe('leads')
    await wrapper.get('[data-qualification-submit]').trigger('click')
    await flushPromises()
    expect(ctx.calls.find(c => c.path.endsWith(`/leads/${LEAD_1}/convert`))?.body).not.toHaveProperty('pipeline_id')
    await wrapper.get('[data-open-created-result]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-testid="deal-panel"]').text()).toContain('Целевая сделка')
    wrapper.unmount()
  })

  it('C17-01/02/07 converts directly after editing a failed command, then reopens by URL', async () => {
    let attempt = 0
    const ctx = setupHarness(`/sales?tab=requests&viewId=${VIEW_1}&company=comp-1#inbox`, call => {
      if (call.path.endsWith('/contacts/' + CONTACT_1)) return jsonResponse({ id: CONTACT_1, full_name: 'Иван Петров' })
      if (call.path.endsWith('/execute')) return jsonResponse({
        viewId: VIEW_1, entityType: 'sales.request', rows: [{ id: REQ_1 }], _fls_masked_fields: [],
      })
      if (call.path.endsWith('/convert')) {
        if (!attempt++) throw new TypeError('Failed to fetch')
        return jsonResponse({ data: { entity_type: 'deal', entity_id: DEAL_1, source_version: 2 } })
      }
      return defaultSalesHandler(call)
    })
    const wrapper = await ctx.mountScreen()
    await wrapper.get(`[data-qualify-request="${REQ_1}"]`).trigger('click')
    await flushPromises()
    await wrapper.get('[data-contact-select]').setValue(CONTACT_1)
    await wrapper.get('[data-qualification-submit]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-qualification-title] input, input[data-qualification-title]').setValue('Новая тема')
    await wrapper.get('[data-qualification-retry]').trigger('click')
    await flushPromises()
    const requests = ctx.calls.filter(c => c.path.endsWith('/convert'))
    expect(requests[1]!.body).toMatchObject({ contact_id: CONTACT_1, title: 'Новая тема' })
    expect(requests[1]!.body).not.toHaveProperty('pipeline_id')
    expect(requests[1]!.headers.get('Idempotency-Key')).not.toBe(requests[0]!.headers.get('Idempotency-Key'))
    await wrapper.get('[data-open-created-result]').trigger('click')
    await flushPromises()
    expect(ctx.router.currentRoute.value.query.viewId).toBeUndefined()
    expect(ctx.router.currentRoute.value.hash).toBe('#inbox')
    expect(wrapper.get('[data-testid="deal-panel"]').text()).toContain('Целевая сделка')
    expect(wrapper.get('[data-deal-client]').text()).toContain('Иван Петров')
    const url = ctx.router.currentRoute.value.fullPath
    wrapper.unmount()
    const reload = await setupHarness(url, defaultSalesHandler).mountScreen()
    expect(reload.get('[data-testid="deal-panel"]').text()).toContain('Целевая сделка')
    reload.unmount()
  })

  it('C17-08 opens a visible duplicate from qualification without losing the selection', async () => {
    const ctx = setupHarness('/sales?tab=requests', call => {
      if (call.path.endsWith('/contacts') && call.method === 'POST') {
        return problemResponse(409, { title: 'Duplicate', existing_id: CONTACT_1 })
      }
      if (call.path.endsWith('/contacts/' + CONTACT_1)) return jsonResponse({ id: CONTACT_1, full_name: 'Иван Петров' })
      return defaultSalesHandler(call)
    })
    const wrapper = await ctx.mountScreen()
    await wrapper.get(`[data-qualify-request="${REQ_1}"]`).trigger('click')
    await flushPromises()
    await wrapper.get('[data-contact-mode="new"]').trigger('click')
    await wrapper.get('[data-create-contact]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-open-contact-conflict]').trigger('click')
    await flushPromises()
    expect(wrapper.get('[data-client-panel-title]').text()).toBe('Иван Петров')
    await wrapper.get('[data-client-panel-close]').trigger('click')
    expect((wrapper.get('[data-contact-select]').element as HTMLSelectElement).value).toBe(CONTACT_1)
    wrapper.unmount()
  })

  it('redirects 409 already_converted to existing deal preserving query params', async () => {
    const ctx = setupHarness(
      '/sales?tab=requests&workspace=acc-1&company=comp-1&view=pipeline',
      (call) => {
        if (call.path === `/api/v1/crm/requests/${REQ_1}/convert` && call.method === 'POST') {
          return problemResponse(409, {
            title: 'Already converted',
            error_code: 'request_already_converted',
          })
        }
        if (call.path === `/api/v1/crm/requests/${REQ_1}` && call.method === 'GET') {
          return jsonResponse({
            data: {
              id: REQ_1,
              subject: 'Запрос на поставку серверов',
              status: 'converted',
              version: 2,
              converted_deal_id: DEAL_1,
            },
          })
        }
        return defaultSalesHandler(call)
      },
    )
    const wrapper = await ctx.mountScreen()

    await wrapper.get(`[data-qualify-request="${REQ_1}"]`).trigger('click')
    await flushPromises()
    await wrapper.get('[data-qualification-submit]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-qualification-conflict]').exists()).toBe(true)
    expect(wrapper.find('[data-existing-result]').text()).toContain(DEAL_1)
    expect(wrapper.find('[data-qualification-submit]').exists()).toBe(false)

    await wrapper.get('[data-open-existing-result]').trigger('click')
    await flushPromises()

    expect(ctx.router.currentRoute.value.query).toMatchObject({
      workspace: 'acc-1',
      company: 'comp-1',
      tab: 'deals',
      view: 'pipeline',
      deal: DEAL_1,
    })
    expect(wrapper.get('[data-testid="deal-panel"]').text()).toContain('Целевая сделка')
    wrapper.unmount()
  })

  it('preserves input on 409 stale_version, 422 validation error, network error (same Idempotency-Key), and fails closed on 403', async () => {
    let convertAttempt = 0
    const convertKeys: string[] = []
    const convertVersions: unknown[] = []

    const ctx = setupHarness('/sales?tab=requests', (call) => {
      if (call.path === `/api/v1/crm/requests/${REQ_1}/convert` && call.method === 'POST') {
        convertAttempt++
        convertKeys.push(call.headers.get('Idempotency-Key') ?? '')
        convertVersions.push(call.body?.version)
        if (convertAttempt === 1) {
          return problemResponse(409, { title: 'Stale version', error_code: 'stale_version' })
        }
        if (convertAttempt === 2) {
          return problemResponse(422, {
            title: 'Некорректные данные',
            error_code: 'validation_failed',
            errors: { title: ['Слишком длинное название'] },
          })
        }
        if (convertAttempt === 3) {
          throw new TypeError('Failed to fetch')
        }
        if (convertAttempt === 4) {
          return jsonResponse({
            data: { entity_type: 'lead', entity_id: LEAD_1, source_version: 4 },
          })
        }
      }
      if (call.path === `/api/v1/crm/requests/${REQ_1}` && call.method === 'GET') {
        return jsonResponse({
          data: { id: REQ_1, subject: 'Старая тема', status: 'new', version: 3 },
        })
      }
      return defaultSalesHandler(call)
    })

    const wrapper = await ctx.mountScreen()
    await wrapper.get(`[data-qualify-request="${REQ_1}"]`).trigger('click')
    await flushPromises()

    const titleInput = wrapper.get('[data-qualification-title] input, input[data-qualification-title]')
    await titleInput.setValue('Моя отредактированная тема')

    // 1) 409 stale_version -> preserves input, rereads version=3
    await wrapper.get('[data-qualification-submit]').trigger('click')
    await flushPromises()
    expect((titleInput.element as HTMLInputElement).value).toBe('Моя отредактированная тема')
    expect(wrapper.find('[data-qualification-version]').text()).toContain('v3')

    // 2) 422 validation_failed -> preserves input, displays field errors, uses new key
    await wrapper.get('[data-qualification-submit]').trigger('click')
    await flushPromises()
    expect((titleInput.element as HTMLInputElement).value).toBe('Моя отредактированная тема')
    expect(wrapper.find('[data-qualification-validation-error]').text()).toContain('Слишком длинное название')
    expect(wrapper.find('[data-qualification-retry]').exists()).toBe(false)
    expect(convertVersions[1]).toBe(3)
    expect(convertKeys[1]).not.toBe(convertKeys[0])

    // 3) Network error -> preserves input, enables retry with SAME idempotency key
    await wrapper.get('[data-qualification-submit]').trigger('click')
    await flushPromises()
    expect((titleInput.element as HTMLInputElement).value).toBe('Моя отредактированная тема')
    expect(wrapper.find('[data-qualification-retry]').exists()).toBe(true)

    // 4) Retry -> sends exact same Idempotency-Key and succeeds
    await wrapper.get('[data-qualification-retry]').trigger('click')
    await flushPromises()
    expect(convertKeys[3]).toBe(convertKeys[2])
    expect(wrapper.find('[data-qualification-success]').text()).toContain(LEAD_1)
    wrapper.unmount()

    // 5) 403 fail-closed on convert
    const ctx403 = setupHarness('/sales?tab=requests', (call) => {
      if (call.path === `/api/v1/crm/requests/${REQ_1}/convert` && call.method === 'POST') {
        return problemResponse(403, {
          title: 'Secret forbidden detail',
          error_code: 'authorization_denied',
        })
      }
      return defaultSalesHandler(call)
    })
    const w403 = await ctx403.mountScreen()
    await w403.get(`[data-qualify-request="${REQ_1}"]`).trigger('click')
    await flushPromises()
    await w403.get('[data-qualification-submit]').trigger('click')
    await flushPromises()

    expect(w403.find('[data-qualification-forbidden]').exists()).toBe(true)
    expect(w403.text()).not.toContain('Secret forbidden detail')
    expect(w403.find('[data-qualification-submit]').exists()).toBe(false)
    expect(w403.find('[data-qualification-retry]').exists()).toBe(false)
    w403.unmount()
  })
})

describe('UI-42 queryScope isolation', () => {
  it('clears state, closes drawer, aborts stale requests and reloads under new company scope', async () => {
    let resolveOldRequest: ((res: Response) => void) | null = null
    let oldRequestAborted = false
    let companySwitchCount = 0

    const ctx = setupHarness('/sales?tab=requests', (call) => {
      const company = call.headers.get('FlexCrm-Company-Id')
      if (call.path === '/api/v1/crm/requests' && call.method === 'GET') {
        if (company === 'comp-1') {
          companySwitchCount++
          if (companySwitchCount === 2) {
            return new Promise<Response>((resolve) => {
              resolveOldRequest = resolve
              call.signal?.addEventListener('abort', () => {
                oldRequestAborted = true
              })
            })
          }
          return jsonResponse({
            data: [{ id: REQ_1, subject: 'Компания 1 запрос', status: 'new', version: 1 }],
            meta: { lead_mode: 'enabled' },
          })
        }
        return jsonResponse({
          data: [{ id: REQ_2, subject: 'Компания 2 запрос', status: 'new', version: 1 }],
          meta: { lead_mode: 'graceful_drain' },
        })
      }
      return defaultSalesHandler(call)
    })

    const wrapper = await ctx.mountScreen()
    expect(wrapper.text()).toContain('Компания 1 запрос')

    await wrapper.get(`[data-qualify-request="${REQ_1}"]`).trigger('click')
    await flushPromises()
    expect(wrapper.find('[data-qualification-sheet]').exists()).toBe(true)

    // Start a slow refresh in comp-1 before switching to comp-2
    await wrapper.get('[data-sales-tab="leads"]').trigger('click')
    await flushPromises()
    await wrapper.get('[data-sales-tab="requests"]').trigger('click')
    await vi.waitFor(() => {
      expect(resolveOldRequest).not.toBeNull()
    })

    // Switch queryScope to comp-2 while comp-1 request is still in-flight
    ctx.session.activeCompanyId = 'comp-2'
    ctx.session.contextEpoch++
    await flushPromises()

    expect(oldRequestAborted).toBe(true)
    expect(wrapper.find('[data-qualification-sheet]').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('Компания 1 запрос')
    expect(wrapper.text()).toContain('Компания 2 запрос')
    expect(wrapper.find('[data-lead-mode-badge]').text()).toContain('graceful_drain')
    expect(
      ctx.calls.some(
        (c) => c.path === '/api/v1/crm/requests' && c.headers.get('FlexCrm-Company-Id') === 'comp-2',
      ),
    ).toBe(true)

    // Even if old comp-1 response resolves late, it must NOT overwrite comp-2 rows
    resolveOldRequest?.(
      jsonResponse({
        data: [{ id: REQ_1, subject: 'УСТАРЕВШИЙ ЗАПРОС ИЗ КОМП 1', status: 'new', version: 1 }],
      }),
    )
    await flushPromises()
    expect(wrapper.text()).not.toContain('УСТАРЕВШИЙ ЗАПРОС ИЗ КОМП 1')
    expect(wrapper.text()).toContain('Компания 2 запрос')
    wrapper.unmount()
  })
})
