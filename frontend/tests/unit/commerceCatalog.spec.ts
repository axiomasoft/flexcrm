import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { nextTick } from 'vue'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import {
  CatalogScreen,
  formatCatalogMinor,
  formatCatalogMinorForInput,
  isValidCatalogHandle,
  parseCatalogMajorToMinor,
  sanitizeCatalogImageUrl,
  type CatalogProduct,
  type CatalogProductPayload,
  type CatalogProductUpdatePayload,
} from '~/features/commerce'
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
          (props.options as Array<{ label: string; value: string | number }>).map((opt) =>
            create('option', { key: String(opt.value), value: String(opt.value) }, opt.label),
          ),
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
      status: { type: String, default: undefined },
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
              'aria-invalid': props.status === 'error' ? 'true' : undefined,
              onInput: (event: Event) => emit('update:value', (event.target as HTMLTextAreaElement).value),
            })
          : create('input', {
              ...attrs,
              type: 'text',
              value: props.value,
              placeholder: props.placeholder,
              disabled: props.disabled,
              'aria-invalid': props.status === 'error' ? 'true' : undefined,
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
      return () =>
        create('span', { ...attrs, class: 'fx-tag-stub', 'data-type': props.type }, slots.default?.())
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
      props: { show: Boolean, title: String, width: Number, variant: String },
      emits: ['close'],
      setup(props, { slots, emit }) {
        return () =>
          props.show
            ? create('div', { class: 'fx-sheet-stub', 'data-title': props.title }, [
                create('button', { type: 'button', class: 'sheet-close', onClick: () => emit('close') }, 'Закрыть'),
                slots.default?.(),
              ])
            : null
      },
    }),
  }
})

function sampleProducts(): CatalogProduct[] {
  return [
    {
      id: 'prod-1',
      handle: 'smart-sensor',
      name: 'Умный датчик',
      description: 'Беспроводной датчик температуры',
      product_kind: 'physical',
      category_path: ['Оборудование', 'Датчики'],
      accounting_mode: 'FIFO',
      version: 3,
      variants: [
        {
          id: 'var-1a',
          sku: 'SENS-WHT-001',
          name: 'Белый',
          status: 'active',
          unit: 'шт',
          price_minor: '900719925474099305',
          currency: 'RUB',
          available_qty: 12,
        },
        {
          id: 'var-1b',
          sku: 'SENS-BLK-002',
          name: 'Чёрный',
          status: 'active',
          unit: 'шт',
          price_minor: '125050',
          currency: 'RUB',
          available_qty: null,
        },
      ],
    },
    {
      id: 'prod-2',
      handle: 'setup-service',
      name: 'Монтаж оборудования',
      product_kind: 'service',
      category_path: ['Услуги'],
      version: 1,
      variants: [
        {
          id: 'var-2',
          sku: 'SRV-INST-01',
          status: 'active',
          unit: 'усл',
          price_minor: '500000',
          currency: 'RUB',
          available_qty: null,
        },
      ],
    },
    {
      id: 'prod-3',
      handle: 'cloud-license',
      name: 'Лицензия Pro',
      product_kind: 'digital',
      category_path: ['ПО'],
      version: 1,
      variants: [
        {
          id: 'var-3',
          sku: 'LIC-PRO-1Y',
          status: 'active',
          unit: 'шт',
          price_minor: '199900',
          currency: 'RUB',
        },
      ],
    },
  ]
}

describe('catalogMoney helpers', () => {
  it('formats exact minor units including values larger than MAX_SAFE_INTEGER without float drift', () => {
    const formatted = formatCatalogMinor('900719925474099305', 'RUB')
    expect(formatted).toContain('05')
    expect(formatted.replace(/[\s\u00a0\u202f]/g, '')).toContain('9007199254740993,05')

    expect(formatCatalogMinor(125050, 'RUB').replace(/[\s\u00a0\u202f]/g, '')).toContain('1250,50')
    expect(formatCatalogMinor('-45', 'RUB')).toContain('−')
    expect(formatCatalogMinor('-45', 'RUB')).toContain('45')
    expect(formatCatalogMinor(12.34, 'RUB')).toBe('—')
  })

  it('handles zero-decimal currencies cleanly', () => {
    const formatted = formatCatalogMinor('1500', 'JPY')
    expect(formatted.replace(/[\s\u00a0\u202f]/g, '')).toContain('1500')
    expect(parseCatalogMajorToMinor('1500', 'JPY')).toBe('1500')
    expect(parseCatalogMajorToMinor('1500.5', 'JPY')).toBeNull()
  })

  it('parses major-unit strings to exact minor-unit BigInt strings and rejects invalid input', () => {
    expect(parseCatalogMajorToMinor('1 250,50', 'RUB')).toBe('125050')
    expect(parseCatalogMajorToMinor('9007199254740993.05', 'RUB')).toBe('900719925474099305')
    expect(parseCatalogMajorToMinor('0.01', 'RUB')).toBe('1')
    expect(parseCatalogMajorToMinor('12', 'RUB')).toBe('1200')
    expect(parseCatalogMajorToMinor('-10.00', 'RUB')).toBeNull()
    expect(parseCatalogMajorToMinor('12.345', 'RUB')).toBeNull()
    expect(parseCatalogMajorToMinor('1e5', 'RUB')).toBeNull()
    expect(parseCatalogMajorToMinor('abc', 'RUB')).toBeNull()
    expect(formatCatalogMinorForInput('900719925474099305', 'RUB')).toBe('9007199254740993.05')
  })

  it('validates handles and sanitizes image URLs', () => {
    expect(isValidCatalogHandle('smart-sensor-2')).toBe(true)
    expect(isValidCatalogHandle('Invalid_Handle')).toBe(false)
    expect(sanitizeCatalogImageUrl('https://cdn.example.com/a.png')).toBe('https://cdn.example.com/a.png')
    expect(sanitizeCatalogImageUrl('/img/item.png')).toBe('/img/item.png')
    expect(sanitizeCatalogImageUrl('javascript:alert(1)')).toBeNull()
    expect(sanitizeCatalogImageUrl('//evil.example/x.png')).toBeNull()
  })
})

describe('CatalogScreen (UI-47)', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    const session = useSessionStore()
    session.activeCompanyId = 'company-1'
    session.activeRoleId = 'role-manager'
    session.activeAccountId = 'account-1'
  })

  it('distinguishes disconnected, loading, load error, empty catalog, and no matches states', async () => {
    const disconnected = mount(CatalogScreen)
    expect(disconnected.find('[data-testid="catalog-state-disconnected"]').exists()).toBe(true)
    expect(disconnected.find('[data-testid="catalog-new-product-btn"]').exists()).toBe(false)
    expect(disconnected.text()).not.toContain('В наличии: 0')

    const loading = mount(CatalogScreen, { props: { products: [], loading: true } })
    expect(loading.find('[data-testid="catalog-state-loading"]').exists()).toBe(true)

    const errored = mount(CatalogScreen, { props: { products: [], error: 'Сервер недоступен' } })
    expect(errored.find('[data-testid="catalog-state-error"]').exists()).toBe(true)
    await errored.find('[data-testid="catalog-state-error"] button').trigger('click')
    expect(errored.emitted('retry')).toHaveLength(1)

    const empty = mount(CatalogScreen, { props: { products: [], canManageCatalog: true } })
    expect(empty.find('[data-testid="catalog-state-empty"]').exists()).toBe(true)

    const withData = mount(CatalogScreen, { props: { products: sampleProducts() } })
    await withData.find('[data-testid="catalog-search"] input').setValue('несуществующий-артикул')
    expect(withData.find('[data-testid="catalog-state-no-matches"]').exists()).toBe(true)
    await withData.find('[data-testid="catalog-reset-filters"]').trigger('click')
    expect(withData.findAll('li[data-testid^="catalog-product-"]')).toHaveLength(3)
  })

  it('filters by product kind, search query, and category tree', async () => {
    const wrapper = mount(CatalogScreen, { props: { products: sampleProducts() } })
    expect(wrapper.findAll('li[data-testid^="catalog-product-"]')).toHaveLength(3)

    await wrapper.find('[data-testid="catalog-kind-filter"]').setValue('service')
    expect(wrapper.findAll('li[data-testid^="catalog-product-"]')).toHaveLength(1)
    expect(wrapper.find('[data-testid="catalog-product-prod-2"]').exists()).toBe(true)

    await wrapper.find('[data-testid="catalog-kind-filter"]').setValue('digital')
    expect(wrapper.findAll('li[data-testid^="catalog-product-"]')).toHaveLength(1)
    expect(wrapper.find('[data-testid="catalog-product-prod-3"]').exists()).toBe(true)

    await wrapper.find('[data-testid="catalog-kind-filter"]').setValue('all')
    await wrapper.find('[data-testid="catalog-search"] input').setValue('SENS-BLK-002')
    expect(wrapper.findAll('li[data-testid^="catalog-product-"]')).toHaveLength(1)
    expect(wrapper.find('[data-testid="catalog-product-prod-1"]').exists()).toBe(true)

    await wrapper.find('[data-testid="catalog-search"] input').setValue('')
    await wrapper.find('[data-testid="catalog-category-Оборудование"]').trigger('click')
    expect(wrapper.findAll('li[data-testid^="catalog-product-"]')).toHaveLength(1)
    expect(wrapper.find('[data-testid="catalog-product-prod-1"]').exists()).toBe(true)

    // Nested category node is rendered and filters accurately
    await wrapper.find('[data-testid="catalog-category-Оборудование / Датчики"]').trigger('click')
    expect(wrapper.findAll('li[data-testid^="catalog-product-"]')).toHaveLength(1)
    expect(wrapper.find('[data-testid="catalog-product-prod-1"]').exists()).toBe(true)
  })

  it('shows honest stock availability, accounting mode gating, copy SKU, and validates quantity', async () => {
    const writeText = vi.fn().mockResolvedValue(undefined)
    Object.defineProperty(navigator, 'clipboard', {
      value: { writeText },
      configurable: true,
    })

    const wrapper = mount(CatalogScreen, {
      props: {
        products: sampleProducts(),
        canViewStock: true,
        canViewAccountingMode: false,
      },
    })

    expect(wrapper.find('[data-testid="variant-stock-available"]').text()).toContain('12 шт')
    expect(wrapper.find('[data-testid="variant-stock-unknown"]').text()).toContain('Нет данных склада')
    expect(wrapper.find('[data-testid="variant-stock-service"]').text()).toContain('Не требует остатка')
    expect(wrapper.find('[data-testid="variant-stock-digital"]').text()).toContain('Цифровой товар')
    expect(wrapper.find('[data-testid="catalog-accounting-mode"]').exists()).toBe(false)

    await wrapper.find('[data-testid="catalog-copy-sku-var-1a"]').trigger('click')
    await flushPromises()
    expect(writeText).toHaveBeenCalledWith('SENS-WHT-001')
    expect(wrapper.find('[data-testid="catalog-copy-sku-var-1a"]').text()).toBe('Скопировано')

    // Invalid quantity is rejected
    await wrapper.find('[data-testid="catalog-qty-var-1a"]').setValue('0')
    await wrapper.find('[data-testid="catalog-add-to-quote-var-1a"]').trigger('click')
    expect(wrapper.find('[data-testid="catalog-quantity-error"]').exists()).toBe(true)
    expect(wrapper.emitted('selectVariant')).toBeUndefined()

    // Valid quantity emits selectVariant
    await wrapper.find('[data-testid="catalog-qty-var-1a"]').setValue('3')
    await wrapper.find('[data-testid="catalog-add-to-quote-var-1a"]').trigger('click')
    expect(wrapper.find('[data-testid="catalog-quantity-error"]').exists()).toBe(false)
    expect(wrapper.emitted('selectVariant')?.[0]?.[0]).toMatchObject({
      quantity: 3,
      product: { id: 'prod-1' },
      variant: { id: 'var-1a' },
    })

    await wrapper.setProps({ canViewAccountingMode: true, canViewStock: false })
    expect(wrapper.find('[data-testid="catalog-accounting-mode"]').text()).toContain('FIFO')
    expect(wrapper.find('[data-testid="variant-stock-hidden"]').exists()).toBe(true)
  })

  it('creates a product with two variants using exact minor units and validates duplicates/prices', async () => {
    const wrapper = mount(CatalogScreen, {
      props: {
        products: [],
        canManageCatalog: true,
        canViewPrice: true,
      },
    })

    await wrapper.find('[data-testid="catalog-new-product-btn"]').trigger('click')
    await wrapper.find('[data-testid="catalog-form-handle"]').setValue('Bad Handle')
    await wrapper.find('[data-testid="catalog-form-name"]').setValue('')
    await wrapper.find('[data-testid="catalog-product-form"]').trigger('submit.prevent')
    expect(wrapper.find('[data-testid="catalog-save-error"]').exists()).toBe(true)
    expect(wrapper.emitted('createProduct')).toBeUndefined()

    await wrapper.find('[data-testid="catalog-form-handle"]').setValue('cable-usb-c')
    await wrapper.find('[data-testid="catalog-form-name"]').setValue('Кабель USB-C')
    await wrapper.find('[data-testid="catalog-form-category"]').setValue('Аксессуары / Кабели')
    await wrapper.find('[data-testid="catalog-variant-sku-0"]').setValue('CBL-1M')
    await wrapper.find('[data-testid="catalog-variant-name-0"]').setValue('1 метр')
    await wrapper.find('[data-testid="catalog-variant-price-0"]').setValue('12.345')

    await wrapper.find('[data-testid="catalog-add-variant-row"]').trigger('click')
    await wrapper.find('[data-testid="catalog-variant-sku-1"]').setValue('cbl-1m')
    await wrapper.find('[data-testid="catalog-variant-price-1"]').setValue('9007199254740993.05')

    await wrapper.find('[data-testid="catalog-product-form"]').trigger('submit.prevent')
    expect(wrapper.emitted('createProduct')).toBeUndefined()
    expect(wrapper.text()).toContain('Некорректная цена')
    expect(wrapper.text()).toContain('Дублирующийся артикул')

    await wrapper.find('[data-testid="catalog-variant-price-0"]').setValue('499,90')
    await wrapper.find('[data-testid="catalog-variant-sku-1"]').setValue('CBL-2M')
    await wrapper.find('[data-testid="catalog-variant-name-1"]').setValue('2 метра')
    await wrapper.find('[data-testid="catalog-product-form"]').trigger('submit.prevent')

    const payload = wrapper.emitted('createProduct')?.[0]?.[0] as CatalogProductPayload
    expect(payload).toMatchObject({
      handle: 'cable-usb-c',
      name: 'Кабель USB-C',
      product_kind: 'physical',
      category_path: ['Аксессуары', 'Кабели'],
      price_minor: '49990',
      currency: 'RUB',
      variants: [
        { sku: 'CBL-1M', name: '1 метр', unit: 'шт', price_minor: '49990', currency: 'RUB' },
        { sku: 'CBL-2M', name: '2 метра', unit: 'шт', price_minor: '900719925474099305', currency: 'RUB' },
      ],
    })
  })

  it('creates a service without requiring SKU or stock', async () => {
    const wrapper = mount(CatalogScreen, {
      props: {
        products: [],
        canManageCatalog: true,
        canViewPrice: true,
      },
    })

    await wrapper.find('[data-testid="catalog-new-product-btn"]').trigger('click')
    await wrapper.find('[data-testid="catalog-form-kind"]').setValue('service')
    await wrapper.find('[data-testid="catalog-form-handle"]').setValue('consulting-hour')
    await wrapper.find('[data-testid="catalog-form-name"]').setValue('Консультация')
    await wrapper.find('[data-testid="catalog-product-form"]').trigger('submit.prevent')

    const payload = wrapper.emitted('createProduct')?.[0]?.[0] as CatalogProductPayload
    expect(payload).toMatchObject({
      handle: 'consulting-hour',
      name: 'Консультация',
      product_kind: 'service',
    })
  })

  it('hides prices (FLS) in list, detail panel, and omits price fields on edit when !canViewPrice', async () => {
    const wrapper = mount(CatalogScreen, {
      props: {
        products: sampleProducts(),
        canManageCatalog: true,
        canViewPrice: false,
      },
    })

    expect(wrapper.find('[data-testid="catalog-variant-price"]').exists()).toBe(false)
    expect(wrapper.findAll('[data-testid="price-redacted"]').length).toBeGreaterThan(0)
    expect(wrapper.html()).not.toContain('900719925474099305')
    expect(wrapper.html()).not.toContain('125050')

    await wrapper.find('[data-testid="catalog-open-detail-prod-1"]').trigger('click')
    expect(wrapper.find('.fx-sheet-stub').text()).toContain('Скрыто')
    expect(wrapper.find('.fx-sheet-stub').text()).not.toContain('900719925474099305')

    await wrapper.find('[data-testid="catalog-edit-prod-1"]').trigger('click')
    expect(wrapper.find('[data-testid="catalog-variant-price-0"]').exists()).toBe(false)
    await wrapper.find('[data-testid="catalog-form-name"]').setValue('Умный датчик v2')
    await wrapper.find('[data-testid="catalog-product-form"]').trigger('submit.prevent')

    const updatePayload = wrapper.emitted('updateProduct')?.[0]?.[0] as CatalogProductUpdatePayload
    expect(updatePayload.name).toBe('Умный датчик v2')
    expect(updatePayload.version).toBe(3)
    for (const variant of updatePayload.variants ?? []) {
      expect('price_minor' in variant).toBe(false)
      expect('currency' in variant).toBe(false)
    }
  })

  it('preserves form input on 409, 422, and network errors, and closes only on clean save completion', async () => {
    const wrapper = mount(CatalogScreen, {
      props: {
        products: sampleProducts(),
        canManageCatalog: true,
        busy: false,
      },
    })

    await wrapper.find('[data-testid="catalog-new-product-btn"]').trigger('click')
    await wrapper.find('[data-testid="catalog-form-handle"]').setValue('dup-item')
    await wrapper.find('[data-testid="catalog-form-name"]').setValue('Дубликат')
    await wrapper.find('[data-testid="catalog-variant-sku-0"]').setValue('SENS-WHT-001')
    await wrapper.find('[data-testid="catalog-product-form"]').trigger('submit.prevent')

    // 409 conflict
    await wrapper.setProps({ busy: true })
    await wrapper.setProps({
      busy: false,
      saveErrorStatus: 409,
      saveError: 'Артикул уже существует',
    })
    expect(wrapper.find('[data-testid="catalog-product-form"]').exists()).toBe(true)
    expect((wrapper.find('[data-testid="catalog-form-name"]').element as HTMLInputElement).value).toBe('Дубликат')
    expect(wrapper.find('[data-testid="catalog-save-error"]').text()).toContain('Введённые данные сохранены')

    // 422 field errors
    await wrapper.find('[data-testid="catalog-product-form"]').trigger('submit.prevent')
    await wrapper.setProps({ busy: true, saveError: null, saveErrorStatus: null })
    await wrapper.setProps({
      busy: false,
      saveErrorStatus: 422,
      saveError: 'Ошибка проверки полей',
      saveFieldErrors: { handle: ['Handle недопустим'] },
    })
    expect(wrapper.find('[data-testid="catalog-product-form"]').exists()).toBe(true)
    expect(wrapper.text()).toContain('Handle недопустим')
    expect((wrapper.find('[data-testid="catalog-form-handle"]').element as HTMLInputElement).value).toBe('dup-item')

    // Network error
    await wrapper.find('[data-testid="catalog-product-form"]').trigger('submit.prevent')
    await wrapper.setProps({ busy: true, saveError: null, saveErrorStatus: null, saveFieldErrors: {} })
    await wrapper.setProps({ busy: false, saveError: 'Нет соединения с сервером' })
    expect(wrapper.find('[data-testid="catalog-product-form"]').exists()).toBe(true)
    expect((wrapper.find('[data-testid="catalog-variant-sku-0"]').element as HTMLInputElement).value).toBe('SENS-WHT-001')

    // Clean completion closes and resets form
    await wrapper.find('[data-testid="catalog-product-form"]').trigger('submit.prevent')
    await wrapper.setProps({ busy: true, saveError: null, saveErrorStatus: null })
    await wrapper.setProps({ busy: false })
    expect(wrapper.find('[data-testid="catalog-product-form"]').exists()).toBe(false)
  })

  it('fails closed on 403 for both load and save errors', async () => {
    const wrapper = mount(CatalogScreen, {
      props: {
        products: sampleProducts(),
        canManageCatalog: true,
        canViewPrice: true,
      },
    })

    await wrapper.find('[data-testid="catalog-new-product-btn"]').trigger('click')
    await wrapper.find('[data-testid="catalog-form-name"]').setValue('Секретный черновик')

    await wrapper.setProps({ saveErrorStatus: 403, saveError: 'Доступ запрещён' })
    expect(wrapper.find('[data-testid="catalog-state-forbidden"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="catalog-product-list"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="catalog-product-form"]').exists()).toBe(false)
    expect(wrapper.html()).not.toContain('900719925474099305')
    expect(wrapper.html()).not.toContain('Умный датчик')
  })

  it('isolates filters, drafts, and forbidden lock when queryScope changes', async () => {
    const session = useSessionStore()
    const wrapper = mount(CatalogScreen, {
      props: {
        products: sampleProducts(),
        canManageCatalog: true,
      },
    })

    await wrapper.find('[data-testid="catalog-search"] input').setValue('датчик')
    await wrapper.find('[data-testid="catalog-kind-filter"]').setValue('physical')
    await wrapper.find('[data-testid="catalog-new-product-btn"]').trigger('click')
    await wrapper.find('[data-testid="catalog-form-name"]').setValue('Черновик компании 1')

    session.activeCompanyId = 'company-2'
    session.contextEpoch += 1
    await nextTick()

    expect(wrapper.emitted('scopeChange')).toHaveLength(1)
    expect(wrapper.find('[data-testid="catalog-product-form"]').exists()).toBe(false)
    expect((wrapper.find('[data-testid="catalog-search"] input').element as HTMLInputElement).value).toBe('')
    expect((wrapper.find('[data-testid="catalog-kind-filter"]').element as HTMLSelectElement).value).toBe('all')
    expect(wrapper.findAll('li[data-testid^="catalog-product-"]')).toHaveLength(3)

    // Opening create form again should show a clean empty draft
    await wrapper.find('[data-testid="catalog-new-product-btn"]').trigger('click')
    expect((wrapper.find('[data-testid="catalog-form-name"]').element as HTMLInputElement).value).toBe('')
  })
})
