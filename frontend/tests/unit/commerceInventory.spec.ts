import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick } from 'vue'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  InventoryScreen,
  type InventoryOption,
  type StockDocumentRecord,
} from '~/features/commerce'
import { clearServerQueryCache, contextSignal } from '~/core/api/clientSingleton'
import { useSessionStore } from '~/stores/session.store'

vi.mock('~/components/ui/controls', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  const FxSelect = def({
    name: 'FxSelect',
    inheritAttrs: true,
    props: {
      value: { type: [String, Number], default: null },
      options: { type: Array, default: () => [] },
      placeholder: { type: String, default: '' },
      disabled: Boolean,
      clearable: Boolean,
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
            ...(props.clearable ? [create('option', { key: '__empty', value: '' }, props.placeholder || '—')] : []),
            ...(props.options as Array<{ label: string; value: string | number }>).map((opt) =>
              create('option', { key: String(opt.value), value: String(opt.value) }, opt.label),
            ),
          ],
        )
    },
  })
  const FxInput = def({
    name: 'FxInput',
    inheritAttrs: true,
    props: {
      value: { type: String, default: '' },
      placeholder: { type: String, default: '' },
      disabled: Boolean,
      type: { type: String, default: 'text' },
      clearable: Boolean,
      inputProps: { type: Object, default: () => ({}) },
    },
    emits: ['update:value'],
    setup(props, { emit, attrs }) {
      return () =>
        props.type === 'textarea'
          ? create('textarea', {
              ...attrs,
              value: props.value,
              placeholder: props.placeholder,
              disabled: props.disabled,
              onInput: (event: Event) => emit('update:value', (event.target as HTMLTextAreaElement).value),
            })
          : create('input', {
              ...attrs,
              type: 'text',
              value: props.value,
              placeholder: props.placeholder,
              disabled: props.disabled,
              ...props.inputProps,
              onInput: (event: Event) => emit('update:value', (event.target as HTMLInputElement).value),
            })
    },
  })
  const FxFlex = def({
    name: 'FxFlex',
    setup(_, { slots, attrs }) {
      return () => create('div', { ...attrs, class: ['fx-flex-stub', attrs.class] }, slots.default?.())
    },
  })
  const FxTag = def({
    name: 'FxTag',
    props: { type: String, size: String },
    setup(props, { slots, attrs }) {
      return () => create('span', { ...attrs, class: 'fx-tag-stub', 'data-type': props.type }, slots.default?.())
    },
  })
  const FxText = def({
    name: 'FxText',
    props: { strong: Boolean, depth: [String, Number] },
    setup(_, { slots, attrs }) {
      return () => create('span', { ...attrs, class: 'fx-text-stub' }, slots.default?.())
    },
  })
  const FxSpin = def({
    name: 'FxSpin',
    setup() {
      return () => create('span', { class: 'fx-spin-stub' })
    },
  })
  return { FxSelect, FxInput, FxFlex, FxTag, FxText, FxSpin }
})

vi.mock('~/components/ui/FxSheet.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxSheet',
      props: { show: Boolean, title: String, width: Number, variant: String, mode: String, busy: Boolean },
      emits: ['close'],
      setup(props, { slots, emit }) {
        return () =>
          props.show
            ? create('div', { role: 'dialog', 'aria-label': props.title, class: 'fx-sheet-stub' }, [
                create('h2', null, props.title),
                create('button', { type: 'button', onClick: () => emit('close') }, 'Закрыть'),
                slots.default?.(),
                slots.footer ? create('div', { class: 'fx-sheet-footer-stub' }, slots.footer()) : null,
              ])
            : null
      },
    }),
  }
})

vi.mock('~/components/ui/FxAlert.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxAlert',
      props: { type: String, title: String, retryLabel: String, retrying: Boolean, closable: Boolean },
      emits: ['retry', 'close'],
      setup(props, { slots, emit }) {
        return () =>
          create('div', { role: props.type === 'error' ? 'alert' : 'status', class: 'fx-alert-stub' }, [
            props.title ? create('strong', null, props.title) : null,
            slots.default?.(),
            props.retryLabel
              ? create('button', { type: 'button', disabled: props.retrying, onClick: () => emit('retry') }, props.retryLabel)
              : null,
          ])
      },
    }),
  }
})

vi.mock('~/components/ui/FxEmptyState.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxEmptyState',
      props: { title: String, description: String, variant: String, actionLabel: String, resetLabel: String },
      emits: ['action', 'reset'],
      setup(props, { emit }) {
        return () =>
          create('div', { role: 'status', 'data-variant': props.variant, class: 'fx-empty-stub' }, [
            create('p', null, props.title),
            props.description ? create('p', null, props.description) : null,
            props.actionLabel
              ? create('button', { type: 'button', onClick: () => emit('action') }, props.actionLabel)
              : null,
            props.resetLabel
              ? create('button', { type: 'button', onClick: () => emit('reset') }, props.resetLabel)
              : null,
          ])
      },
    }),
  }
})

vi.mock('~/components/ui/FxButton.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxButton',
      props: { type: String, size: String, secondary: Boolean, loading: Boolean, disabled: Boolean },
      setup(props, { slots, attrs }) {
        return () =>
          create(
            'button',
            {
              ...attrs,
              type: 'button',
              disabled: props.disabled || props.loading,
              onClick: (event: MouseEvent) => {
                if (props.disabled || props.loading) return
                const handler = attrs.onClick
                if (typeof handler === 'function') handler(event)
              },
            },
            slots.default?.(),
          )
      },
    }),
  }
})

vi.mock('~/components/ui/FxSearchInput.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxSearchInput',
      props: { modelValue: { type: String, default: '' }, placeholder: String, label: String, disabled: Boolean },
      emits: ['update:modelValue'],
      setup(props, { emit }) {
        return () =>
          create('input', {
            type: 'search',
            value: props.modelValue,
            placeholder: props.placeholder,
            'aria-label': props.label,
            disabled: props.disabled,
            onInput: (event: Event) => emit('update:modelValue', (event.target as HTMLInputElement).value),
          })
      },
    }),
  }
})

vi.mock('~/components/ui/FxSurface.vue', async () => {
  const { defineComponent: def, h: create } = await import('vue')
  return {
    default: def({
      name: 'FxSurface',
      setup(_, { slots, attrs }) {
        return () => create('div', { ...attrs, class: 'fx-surface-stub' }, slots.default?.())
      },
    }),
  }
})

const STORES: InventoryOption[] = [
  { id: 'store-1', label: 'Основной магазин', code: 'MAIN' },
  { id: 'store-2', label: 'Филиал Север', code: 'NORTH' },
]

const CHANNELS: InventoryOption[] = [
  { id: 'ch-1', label: 'B2B Канал', code: 'B2B' },
  { id: 'ch-2', label: 'Розница', code: 'RET' },
]

const WAREHOUSES: InventoryOption[] = [
  { id: 'wh-1', label: 'Центральный склад' },
  { id: 'wh-2', label: 'Склад Восток' },
]

const SAMPLE_DOCS: StockDocumentRecord[] = [
  {
    id: 'doc-receipt',
    store_id: 'store-1',
    channel_id: 'ch-1',
    source_location_id: 'wh-1',
    number: 'SD-REC-001',
    kind: 'receipt',
    state: 'draft',
    occurred_at: '2026-12-20T10:00:00Z',
    source_ref: 'Накладная #44',
    version: 1,
    lines: [{ line_no: 1, item_id: 'var-100', unit: 'шт', quantity_units: 10 }],
  },
  {
    id: 'doc-issue',
    store_id: 'store-1',
    channel_id: 'ch-1',
    source_location_id: 'wh-1',
    number: 'SD-ISS-002',
    kind: 'issue',
    state: 'posted',
    occurred_at: '2026-12-21T09:00:00Z',
    source_ref: 'Заказ #99',
    version: 2,
    lines: [{ line_no: 1, item_id: 'var-200', unit: 'шт', quantity_units: 4 }],
  },
  {
    id: 'doc-transfer-same',
    store_id: 'store-1',
    channel_id: 'ch-1',
    source_location_id: 'wh-1',
    target_location_id: 'wh-1',
    number: 'SD-TRN-003',
    kind: 'transfer',
    state: 'draft',
    occurred_at: '2026-12-21T12:00:00Z',
    version: 1,
    lines: [{ line_no: 1, item_id: 'var-300', unit: 'шт', quantity_units: 5 }],
  },
  {
    id: 'doc-writeoff',
    store_id: 'store-1',
    channel_id: 'ch-1',
    source_location_id: 'wh-1',
    number: 'SD-WRO-004',
    kind: 'writeoff',
    state: 'draft',
    occurred_at: '2026-12-22T08:00:00Z',
    reversal_reason: 'Бой при приёмке',
    version: 1,
    lines: [{ line_no: 1, item_id: 'var-400', unit: 'шт', quantity_units: 12 }],
  },
]

function jsonResponse(body: unknown, status = 200): Response {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

describe('commerce InventoryScreen (UI-49)', () => {
  let fetchSpy: ReturnType<typeof vi.spyOn>

  beforeEach(() => {
    setActivePinia(createPinia())
    const session = useSessionStore()
    session.activeCompanyId = 'comp-1'
    session.activeRoleId = 'role-warehouse'
    session.activeAccountId = 'acc-1'
    session.sessionEpoch = 1
    session.contextEpoch = 1
    fetchSpy = vi.spyOn(globalThis, 'fetch')
  })

  afterEach(() => {
    fetchSpy.mockRestore()
    vi.restoreAllMocks()
  })

  it('sends FlexCrm-Company-Id, FlexCrm-Active-Role and AbortSignal on list fetch and supports Laravel data envelope', async () => {
    fetchSpy.mockResolvedValueOnce(jsonResponse({ data: SAMPLE_DOCS }))

    const wrapper = mount(InventoryScreen, {
      props: {
        storeId: 'store-1',
        channelId: 'ch-1',
        stores: STORES,
        channels: CHANNELS,
        warehouses: WAREHOUSES,
      },
    })
    await flushPromises()

    expect(fetchSpy).toHaveBeenCalledTimes(1)
    const [url, init] = fetchSpy.mock.calls[0]!
    expect(String(url)).toContain('/api/v1/commerce/stock-documents?')
    expect(String(url)).toContain('store_id=store-1')
    expect(String(url)).toContain('channel_id=ch-1')

    const headers = init?.headers as Record<string, string>
    expect(headers['FlexCrm-Company-Id']).toBe('comp-1')
    expect(headers['FlexCrm-Active-Role']).toBe('role-warehouse')
    expect(init?.signal).toBeInstanceOf(AbortSignal)
    expect(init?.signal?.aborted).toBe(false)

    // Verify receipt, issue, transfer, writeoff documents rendered
    expect(wrapper.text()).toContain('SD-REC-001')
    expect(wrapper.text()).toContain('SD-ISS-002')
    expect(wrapper.text()).toContain('SD-TRN-003')
    expect(wrapper.text()).toContain('SD-WRO-004')
    expect(wrapper.text()).toContain('Приход')
    expect(wrapper.text()).toContain('Расход')
    expect(wrapper.text()).toContain('Перемещение')
    expect(wrapper.text()).toContain('Списание')
  })

  it('aborts in-flight requests when contextSignal is cancelled on queryScope change', async () => {
    let capturedSignal: AbortSignal | undefined
    fetchSpy.mockImplementationOnce((_url, init) => {
      capturedSignal = init?.signal as AbortSignal
      return new Promise(() => {})
    })

    const ctxBefore = contextSignal()
    mount(InventoryScreen, {
      props: { storeId: 'store-1', channelId: 'ch-1' },
    })
    await nextTick()

    expect(capturedSignal).toBeInstanceOf(AbortSignal)
    expect(capturedSignal?.aborted).toBe(false)
    clearServerQueryCache()
    expect(ctxBefore.aborted).toBe(true)
    expect(capturedSignal?.aborted).toBe(true)
  })

  it('prompts for store and channel without firing a request when selectors are missing', async () => {
    const wrapper = mount(InventoryScreen, {
      props: { stores: STORES, channels: CHANNELS },
    })
    await flushPromises()

    expect(fetchSpy).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('Выберите склад и канал')
  })

  it('filters documents by kind and search, shows empty search state and resets filters', async () => {
    fetchSpy.mockImplementation(async (url) => {
      const parsed = new URL(String(url), 'http://localhost')
      const kind = parsed.searchParams.get('kind')
      const filtered = kind ? SAMPLE_DOCS.filter((doc) => doc.kind === kind) : SAMPLE_DOCS
      return jsonResponse({ items: filtered })
    })

    const wrapper = mount(InventoryScreen, {
      props: {
        storeId: 'store-1',
        channelId: 'ch-1',
        stores: STORES,
        channels: CHANNELS,
        warehouses: WAREHOUSES,
      },
    })
    await flushPromises()

    const kindSelect = wrapper.find('select[aria-label="Тип операции"]')
    await kindSelect.setValue('writeoff')
    await flushPromises()

    expect(wrapper.text()).toContain('SD-WRO-004')
    expect(wrapper.text()).not.toContain('SD-REC-001')

    const searchInput = wrapper.find('input[type="search"]')
    await searchInput.setValue('несуществующий-номер')
    await nextTick()

    expect(wrapper.text()).toContain('Документы не найдены')
    const resetBtn = wrapper.findAll('button').find((b) => b.text().includes('Сбросить фильтры'))
    expect(resetBtn).toBeTruthy()
    await resetBtn!.trigger('click')
    await flushPromises()

    expect(wrapper.text()).toContain('SD-REC-001')
  })

  it('shows empty state when store has no documents', async () => {
    fetchSpy.mockResolvedValueOnce(jsonResponse({ data: [] }))

    const wrapper = mount(InventoryScreen, {
      props: { storeId: 'store-1', channelId: 'ch-1' },
    })
    await flushPromises()

    expect(wrapper.text()).toContain('Документов нет')
    expect(wrapper.text()).toContain('Новый документ')
  })

  it('renders error alert with local retry and recovers on retry', async () => {
    fetchSpy
      .mockResolvedValueOnce(jsonResponse({ detail: 'Сервис склада временно недоступен.' }, 503))
      .mockResolvedValueOnce(jsonResponse({ data: [SAMPLE_DOCS[0]] }))

    const wrapper = mount(InventoryScreen, {
      props: { storeId: 'store-1', channelId: 'ch-1' },
    })
    await flushPromises()

    const alert = wrapper.find('[role="alert"]')
    expect(alert.exists()).toBe(true)
    expect(alert.text()).toContain('Сервис склада временно недоступен.')

    const retryBtn = alert.findAll('button').find((b) => b.text() === 'Повторить')
    expect(retryBtn).toBeTruthy()
    await retryBtn!.trigger('click')
    await flushPromises()

    expect(fetchSpy).toHaveBeenCalledTimes(2)
    expect(wrapper.text()).toContain('SD-REC-001')
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
  })

  it('fails closed on 403 by clearing rows, hiding actions and showing forbidden state', async () => {
    fetchSpy.mockResolvedValueOnce(jsonResponse({ detail: 'Доступ запрещён' }, 403))

    const wrapper = mount(InventoryScreen, {
      props: { storeId: 'store-1', channelId: 'ch-1', stores: STORES, channels: CHANNELS },
    })
    await flushPromises()

    expect(wrapper.find('[data-variant="forbidden"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Недостаточно прав')
    expect(wrapper.text()).not.toContain('SD-REC-001')
    expect(wrapper.text()).not.toContain('Новый документ')
    expect(wrapper.text()).not.toContain('Повторить')
  })

  it('clears previous store rows and resets state when store_id changes', async () => {
    fetchSpy
      .mockResolvedValueOnce(jsonResponse({ data: [SAMPLE_DOCS[0]] }))
      .mockResolvedValueOnce(jsonResponse({ data: [{ ...SAMPLE_DOCS[1], store_id: 'store-2', number: 'SD-NORTH-999' }] }))

    const wrapper = mount(InventoryScreen, {
      props: {
        storeId: 'store-1',
        channelId: 'ch-1',
        stores: STORES,
        channels: CHANNELS,
      },
    })
    await flushPromises()
    expect(wrapper.text()).toContain('SD-REC-001')

    const storeSelect = wrapper.find('select[aria-label="Склад"]')
    await storeSelect.setValue('store-2')
    await flushPromises()

    expect(wrapper.text()).not.toContain('SD-REC-001')
    expect(wrapper.text()).toContain('SD-NORTH-999')
    expect(String(fetchSpy.mock.calls[1]?.[0])).toContain('store_id=store-2')
  })

  it('isolates queryScope changes by clearing old rows, unlocking 403 and refetching with new headers', async () => {
    const session = useSessionStore()
    fetchSpy
      .mockResolvedValueOnce(jsonResponse({ detail: 'Forbidden' }, 403))
      .mockResolvedValueOnce(jsonResponse({ data: [SAMPLE_DOCS[0]] }))

    const wrapper = mount(InventoryScreen, {
      props: { storeId: 'store-1', channelId: 'ch-1' },
    })
    await flushPromises()
    expect(wrapper.find('[data-variant="forbidden"]').exists()).toBe(true)

    session.activeCompanyId = 'comp-2'
    session.activeRoleId = 'role-admin'
    session.contextEpoch = 2
    await flushPromises()

    expect(fetchSpy).toHaveBeenCalledTimes(2)
    const secondHeaders = fetchSpy.mock.calls[1]?.[1]?.headers as Record<string, string>
    expect(secondHeaders['FlexCrm-Company-Id']).toBe('comp-2')
    expect(secondHeaders['FlexCrm-Active-Role']).toBe('role-admin')
    expect(wrapper.find('[data-variant="forbidden"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('SD-REC-001')
  })

  it('blocks posting when transfer has identical source and target warehouses or insufficient stock', async () => {
    fetchSpy.mockResolvedValueOnce(jsonResponse({ data: SAMPLE_DOCS }))

    const wrapper = mount(InventoryScreen, {
      props: {
        storeId: 'store-1',
        channelId: 'ch-1',
        warehouses: WAREHOUSES,
        availableStock: { 'wh-1:var-400': 5 },
      },
    })
    await flushPromises()

    // Same-warehouse transfer blocker
    const transferRow = wrapper.find('[data-document-id="doc-transfer-same"]')
    await transferRow.findAll('button').find((b) => b.text() === 'Провести')!.trigger('click')
    await nextTick()

    expect(wrapper.text()).toContain('Склад-источник и склад-получатель не могут совпадать.')
    const confirmBtn1 = wrapper.findAll('button').find((b) => b.text() === 'Подтвердить проведение')
    expect(confirmBtn1?.attributes('disabled')).toBeDefined()

    // Close and test insufficient stock writeoff blocker
    await wrapper.findAll('button').find((b) => b.text() === 'Назад')!.trigger('click')
    const writeoffRow = wrapper.find('[data-document-id="doc-writeoff"]')
    await writeoffRow.findAll('button').find((b) => b.text() === 'Провести')!.trigger('click')
    await nextTick()

    expect(wrapper.text()).toContain('недостаточно остатка')
    const confirmBtn2 = wrapper.findAll('button').find((b) => b.text() === 'Подтвердить проведение')
    expect(confirmBtn2?.attributes('disabled')).toBeDefined()
  })

  it('posts receipt with context headers, AbortSignal and Idempotency-Key', async () => {
    fetchSpy
      .mockResolvedValueOnce(jsonResponse({ data: [SAMPLE_DOCS[0]] }))
      .mockResolvedValueOnce(jsonResponse({ data: { state: 'queued', operationId: 'op-1' } }))
      .mockResolvedValueOnce(jsonResponse({ data: [{ ...SAMPLE_DOCS[0], state: 'posting', version: 2 }] }))

    const wrapper = mount(InventoryScreen, {
      props: { storeId: 'store-1', channelId: 'ch-1', warehouses: WAREHOUSES },
    })
    await flushPromises()

    const row = wrapper.find('[data-document-id="doc-receipt"]')
    await row.findAll('button').find((b) => b.text() === 'Провести')!.trigger('click')
    await nextTick()

    const confirmBtn = wrapper.findAll('button').find((b) => b.text() === 'Подтвердить проведение')!
    expect(confirmBtn.attributes('disabled')).toBeUndefined()
    await confirmBtn.trigger('click')
    await flushPromises()

    expect(fetchSpy).toHaveBeenCalledTimes(3)
    const [postUrl, postInit] = fetchSpy.mock.calls[1]!
    expect(String(postUrl)).toContain('/api/v1/commerce/stock-documents/doc-receipt/post')
    expect(postInit?.method).toBe('POST')
    const postHeaders = postInit?.headers as Record<string, string>
    expect(postHeaders['FlexCrm-Company-Id']).toBe('comp-1')
    expect(postHeaders['FlexCrm-Active-Role']).toBe('role-warehouse')
    expect(postHeaders['Idempotency-Key']).toBeTruthy()
    expect(postInit?.signal).toBeInstanceOf(AbortSignal)
  })

  it('requires reason when reversing a posted document and sends context headers', async () => {
    fetchSpy
      .mockResolvedValueOnce(jsonResponse({ data: [SAMPLE_DOCS[1]] }))
      .mockResolvedValueOnce(jsonResponse({ data: { state: 'queued', operationId: 'op-rev' } }))
      .mockResolvedValueOnce(jsonResponse({ data: [{ ...SAMPLE_DOCS[1], state: 'reversed', version: 3 }] }))

    const wrapper = mount(InventoryScreen, {
      props: { storeId: 'store-1', channelId: 'ch-1', warehouses: WAREHOUSES },
    })
    await flushPromises()

    await wrapper.find('[data-document-id="doc-issue"]').findAll('button').find((b) => b.text() === 'Сторнировать')!.trigger('click')
    await nextTick()

    // Submit without reason -> validation error, no fetch
    const dialog = wrapper.find('[role="dialog"]')
    await dialog.findAll('button').find((b) => b.text() === 'Сторнировать')!.trigger('click')
    await nextTick()
    expect(wrapper.text()).toContain('Укажите причину отмены проведения.')
    expect(fetchSpy).toHaveBeenCalledTimes(1)

    await dialog.find('textarea').setValue('Ошибка пересчёта')
    await dialog.findAll('button').find((b) => b.text() === 'Сторнировать')!.trigger('click')
    await flushPromises()

    const [revUrl, revInit] = fetchSpy.mock.calls[1]!
    expect(String(revUrl)).toContain('/api/v1/commerce/stock-documents/doc-issue/reverse')
    const revHeaders = revInit?.headers as Record<string, string>
    expect(revHeaders['FlexCrm-Company-Id']).toBe('comp-1')
    expect(revHeaders['FlexCrm-Active-Role']).toBe('role-warehouse')
    expect(revHeaders['Idempotency-Key']).toBeTruthy()
    expect(revInit?.signal).toBeInstanceOf(AbortSignal)
    expect(JSON.parse(String(revInit?.body))).toMatchObject({
      expectedVersion: 2,
      reason: 'Ошибка пересчёта',
    })
  })
})
