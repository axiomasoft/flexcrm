import selectionBarSource from '~/components/ui/FxSelectionBar.vue?raw'
import { mount } from '@vue/test-utils'
import { computed, defineComponent, h, nextTick, ref, vaporInteropPlugin, watch } from 'vue'
import { NConfigProvider } from 'naive-ui'
import { describe, expect, it, vi } from 'vitest'
import {
  FxAlert,
  FxEmptyState,
  FxPager,
  FxSearchInput,
  FxSelectionBar,
  FxSurface,
  FxViewBar,
} from '~/components/ui'

function mountWithProvider(component: any, props: Record<string, any> = {}, slots: Record<string, any> = {}) {
  return mount(
    defineComponent({
      setup() {
        return () => h(NConfigProvider, null, { default: () => h(component, props, slots) })
      },
    }),
    {
      global: {
        plugins: [vaporInteropPlugin],
      },
    },
  )
}

describe('UI-04 barrel exports', () => {
  it('exports all unified list, selection and state components', () => {
    expect(FxViewBar).toBeTruthy()
    expect(FxSelectionBar).toBeTruthy()
    expect(FxSurface).toBeTruthy()
    expect(FxSearchInput).toBeTruthy()
    expect(FxPager).toBeTruthy()
    expect(FxEmptyState).toBeTruthy()
    expect(FxAlert).toBeTruthy()
  })
})

describe('FxViewBar', () => {
  const options = [
    { id: 'list', label: 'Список', icon: 'list' },
    { id: 'grid', label: 'Плитка', icon: 'grid' },
    { id: 'kanban', label: 'Канбан', disabled: true },
  ] as const

  it('renders accessible radiogroup, switches enabled views and ignores disabled option', async () => {
    const selected = ref('list')
    const wrapper = mountWithProvider(FxViewBar, {
      modelValue: selected.value,
      options,
      label: 'Представление',
      'onUpdate:modelValue': (id: string) => { selected.value = id },
    })

    const group = wrapper.find('[role="radiogroup"]')
    expect(group.exists()).toBe(true)
    expect(group.attributes('aria-label')).toBe('Представление')

    const radios = wrapper.findAll('input[type="radio"]')
    expect(radios).toHaveLength(3)
    expect(radios[0]!.element.checked).toBe(true)
    expect(radios[2]!.attributes('disabled')).toBeDefined()

    const buttons = wrapper.findAll('[data-view-id]')
    expect(buttons[0]!.attributes('aria-label')).toBe('Список')
    expect(buttons[1]!.attributes('aria-label')).toBe('Плитка')

    await radios[1]!.setValue(true)
    await nextTick()
    expect(selected.value).toBe('grid')

    await radios[2]!.trigger('change')
    await nextTick()
    expect(selected.value).toBe('grid')
  })
})

describe('FxSelectionBar', () => {
  const actions = [
    { id: 'star', label: 'В избранное' },
    { id: 'delete', label: 'Удалить', disabled: true, reason: 'Нет прав на удаление' },
  ] as const

  it('uses the same single-row height for idle and long selection actions', async () => {
    // Vitest does not inject SFC styles by default. Apply the component rules to the mounted DOM.
    const style = document.createElement('style')
    style.textContent = selectionBarSource.split('<style scoped>')[1]!.split('</style>')[0]!
    document.head.append(style)
    const reason = 'Недостаточно прав для выполнения операции '.repeat(5)
    const wrapper = mount(FxSelectionBar, {
      attachTo: document.body,
      props: {
        count: 0, label: 'Выбрано',
        actions: Array.from({ length: 5 }, (_, i) => ({
          id: String(i), label: 'Переместить в другой проект', disabled: true, reason,
        })),
      },
      slots: { idle: () => h('button', 'Поиск') },
      global: { plugins: [vaporInteropPlugin] },
    })
    try {
      for (const count of [0, 1, 100, 0]) {
        await wrapper.setProps({ count })
        const bar = wrapper.get('[role="group"]').element as HTMLElement
        bar.style.setProperty('--layout-control-medium', '32px')
        bar.style.setProperty('--spacing-xs', '4px')
        const css = getComputedStyle(bar)
        expect(css.flexWrap).toBe('nowrap')
        expect(css.overflowX).toBe('auto')
        expect(css.height).toBe('calc(32px + 4px * 2 + 2px)')
        if (count) expect(wrapper.get('small').attributes('title')).toBe(reason)
      }
    } finally {
      wrapper.unmount()
      style.remove()
    }
  })

  it('replaces idle commands with selection actions without rendering both sets simultaneously', async () => {
    const count = ref(0)
    const emitted: string[] = []
    const wrapper = mount(
      defineComponent({
        setup() {
          return () => h(NConfigProvider, null, {
            default: () => h(FxSelectionBar, {
              count: count.value,
              label: 'Выбрано',
              actions,
              onAction: (id: string) => emitted.push(`action:${id}`),
              onClear: () => { count.value = 0; emitted.push('clear') },
            }, {
              idle: () => h('button', { class: 'idle-cmd' }, 'Команда списка'),
            }),
          })
        },
      }),
      { global: { plugins: [vaporInteropPlugin] } },
    )

    expect(wrapper.find('.fx-selection-bar__idle').exists()).toBe(true)
    expect(wrapper.find('.fx-selection-bar').exists()).toBe(false)
    expect(wrapper.find('[role="status"]').text()).toBe('')

    count.value = 3
    await nextTick()

    expect(wrapper.find('.fx-selection-bar__idle').exists()).toBe(false)
    expect(wrapper.find('.fx-selection-bar').exists()).toBe(true)
    expect(wrapper.find('[role="status"]').text()).toBe('Выбрано: 3')
    expect(wrapper.find('.fx-selection-bar__count').text()).toBe('Выбрано: 3')

    const disabledBtn = wrapper.findAll('button').find((b) => b.text() === 'Удалить')!
    const reasonId = disabledBtn.attributes('aria-describedby')
    expect(reasonId).toBeTruthy()
    expect(wrapper.find(`#${reasonId}`).text()).toBe('Нет прав на удаление')
    await disabledBtn.trigger('click')
    expect(emitted).toEqual([])

    await wrapper.findAll('button').find((b) => b.text() === 'В избранное')!.trigger('click')
    expect(emitted).toEqual(['action:star'])

    await wrapper.find('.fx-selection-bar__clear').trigger('click')
    await nextTick()
    expect(count.value).toBe(0)
    expect(wrapper.find('.fx-selection-bar__idle').exists()).toBe(true)
    expect(wrapper.find('.fx-selection-bar').exists()).toBe(false)
  })

  it('reserves space when requested and disables actions while busy', async () => {
    const wrapper = mountWithProvider(FxSelectionBar, {
      count: 0,
      label: 'Выбрано',
      actions: [{ id: 'move', label: 'Переместить' }],
      reserveHeight: true,
    })
    expect(wrapper.find('.fx-selection-bar__idle--empty').attributes('aria-hidden')).toBe('true')

    const onAction = vi.fn()
    const onClear = vi.fn()
    const busyWrapper = mountWithProvider(FxSelectionBar, {
      count: 2,
      label: 'Выбрано',
      actions: [{ id: 'move', label: 'Переместить' }],
      busy: true,
      onAction,
      onClear,
    })
    const buttons = busyWrapper.findAll('button')
    expect(buttons.every((b) => b.attributes('disabled') !== undefined)).toBe(true)
    await buttons[0]!.trigger('click')
    await buttons[1]!.trigger('click')
    expect(onAction).not.toHaveBeenCalled()
    expect(onClear).not.toHaveBeenCalled()
  })
})

describe('FxSearchInput', () => {
  it('supports v-model, maxlength, loading, disabled, aria-label and long input', async () => {
    const query = ref('')
    const onClear = vi.fn()
    const wrapper = mount(
      defineComponent({
        setup() {
          return () => h(NConfigProvider, null, {
            default: () => h(FxSearchInput, {
              modelValue: query.value,
              'onUpdate:modelValue': (v: string) => { query.value = v },
              placeholder: 'Поиск на диске',
              inputId: 'drive-search',
              loading: true,
              onClear,
            }),
          })
        },
      }),
      { global: { plugins: [vaporInteropPlugin] } },
    )

    const input = wrapper.find('input')
    expect(input.attributes('id')).toBe('drive-search')
    expect(input.attributes('aria-label')).toBe('Поиск на диске')
    expect(input.attributes('enterkeyhint')).toBe('search')
    expect(input.attributes('maxlength')).toBe('200')

    const longName = 'Очень_длинное_название_документа_для_проверки_переноса_'.repeat(3)
    await input.setValue(longName)
    expect(query.value).toBe(longName)
  })
})

describe('FxPager', () => {
  it('handles 0, 1 and 100 records, out-of-range page and loading state', async () => {
    const page = ref(1)
    const total = ref(0)
    const loading = ref(false)
    const wrapper = mount(
      defineComponent({
        setup() {
          return () => h(NConfigProvider, null, {
            default: () => h(FxPager, {
              modelValue: page.value,
              'onUpdate:modelValue': (p: number) => { page.value = p },
              total: total.value,
              size: 20,
              loading: loading.value,
              showTotal: true,
            }),
          })
        },
      }),
      { global: { plugins: [vaporInteropPlugin] } },
    )

    // 0 records at page 1 -> hidden
    expect(wrapper.find('nav').exists()).toBe(false)

    // 0 records at page 2 (out of range) -> shows recovery button
    page.value = 2
    await nextTick()
    expect(wrapper.find('nav').exists()).toBe(true)
    expect(wrapper.text()).toContain('Страница пуста')
    await wrapper.findAll('button').find((b) => b.text() === 'Назад')!.trigger('click')
    expect(page.value).toBe(1)

    // 1 record -> hidden at page 1
    total.value = 1
    await nextTick()
    expect(wrapper.find('nav').exists()).toBe(false)

    // 100 records -> 5 pages
    total.value = 100
    await nextTick()
    expect(wrapper.find('nav').exists()).toBe(true)
    expect(wrapper.find('.fx-pager__status').text()).toContain('1 из 5')
    expect(wrapper.find('.fx-pager__status').text()).toContain('· 100')

    const prev = () => wrapper.findAll('button').find((b) => b.text() === 'Назад')!
    const next = () => wrapper.findAll('button').find((b) => b.text() === 'Далее')!
    expect(prev().attributes('disabled')).toBeDefined()
    expect(next().attributes('disabled')).toBeUndefined()

    await next().trigger('click')
    expect(page.value).toBe(2)
    expect(wrapper.find('.fx-pager__status').text()).toContain('2 из 5')

    // Loading disables both buttons during slow response
    loading.value = true
    await nextTick()
    expect(prev().attributes('disabled')).toBeDefined()
    expect(next().attributes('disabled')).toBeDefined()
    await next().trigger('click')
    expect(page.value).toBe(2)

    loading.value = false
    page.value = 5
    await nextTick()
    expect(next().attributes('disabled')).toBeDefined()
    expect(prev().attributes('disabled')).toBeUndefined()

    // Invalid page < 1 keeps Back disabled
    page.value = 0
    await nextTick()
    expect(prev().attributes('disabled')).toBeDefined()
  })
})

describe('FxEmptyState & FxAlert', () => {
  it('offers first action for empty section and reset for empty search', async () => {
    const onAction = vi.fn()
    const section = mountWithProvider(FxEmptyState, {
      title: 'На диске пока нет файлов',
      description: 'Создайте папку или загрузите документ.',
      actionLabel: 'Создать папку',
      onAction,
    })
    expect(section.find('[role="status"]').attributes('data-variant')).toBe('default')
    await section.findAll('button').find((b) => b.text() === 'Создать папку')!.trigger('click')
    expect(onAction).toHaveBeenCalledTimes(1)

    const onReset = vi.fn()
    const searchEmpty = mountWithProvider(FxEmptyState, {
      variant: 'search',
      title: 'Ничего не найдено по запросу ' + 'длинный_запрос_'.repeat(5),
      resetLabel: 'Сбросить фильтры',
      onReset,
    })
    expect(searchEmpty.find('[role="status"]').attributes('data-variant')).toBe('search')
    await searchEmpty.findAll('button').find((b) => b.text() === 'Сбросить фильтры')!.trigger('click')
    expect(onReset).toHaveBeenCalledTimes(1)

    const forbidden = mountWithProvider(FxEmptyState, {
      variant: 'forbidden',
      title: 'Нет доступа',
    })
    expect(forbidden.find('[role="status"]').attributes('data-variant')).toBe('forbidden')
  })

  it('forwards title, semantic role, close and local retry in FxAlert', async () => {
    const onRetry = vi.fn()
    const onClose = vi.fn()
    const wrapper = mountWithProvider(FxAlert, {
      type: 'error',
      title: 'Ошибка загрузки',
      retryLabel: 'Повторить',
      closable: true,
      onRetry,
      onClose,
    }, {
      default: () => 'Сервер временно недоступен',
    })

    const alert = wrapper.find('[role="alert"]')
    expect(alert.exists()).toBe(true)
    expect(wrapper.text()).toContain('Ошибка загрузки')
    expect(wrapper.text()).toContain('Сервер временно недоступен')

    await wrapper.findAll('button').find((b) => b.text() === 'Повторить')!.trigger('click')
    expect(onRetry).toHaveBeenCalledTimes(1)

    const info = mountWithProvider(FxAlert, { type: 'info' }, { default: () => 'Готово' })
    expect(info.find('[role="status"]').exists()).toBe(true)

    const retrying = mountWithProvider(FxAlert, {
      type: 'error',
      retryLabel: 'Повторить',
      retrying: true,
      onRetry,
    })
    expect(retrying.findAll('button').find((b) => b.text() === 'Повторить')!.attributes('disabled')).toBeDefined()
  })
})

describe('FxSurface and integrated list scenarios', () => {
  it('keeps toolbar/footer mounted across states, supports refreshing and local retry', async () => {
    const state = ref<'pending' | 'empty' | 'error' | 'ready'>('pending')
    const refreshing = ref(false)
    const retries = ref(0)
    const wrapper = mount(
      defineComponent({
        setup() {
          return () => h(NConfigProvider, null, {
            default: () => h(FxSurface, {
              state: state.value,
              label: 'Проекты',
              refreshing: refreshing.value,
              errorMessage: 'Сбой получения списка проектов',
              onRetry: () => { retries.value++; state.value = 'ready' },
            }, {
              toolbar: () => h('div', { class: 'tb' }, 'Поиск и фильтры'),
              footer: () => h('div', { class: 'ft' }, 'Пагинация'),
              default: () => h('div', { class: 'rows' }, 'Проект Альфа'),
            }),
          })
        },
      }),
      { global: { plugins: [vaporInteropPlugin] } },
    )

    expect(wrapper.find('.fx-surface').attributes('aria-busy')).toBe('true')
    expect(wrapper.find('.tb').exists()).toBe(true)
    expect(wrapper.find('.ft').exists()).toBe(true)

    state.value = 'error'
    await nextTick()
    expect(wrapper.find('[role="alert"]').text()).toContain('Сбой получения списка проектов')
    expect(wrapper.find('.tb').exists()).toBe(true)
    await wrapper.findAll('button').find((b) => b.text() === 'Повторить')!.trigger('click')
    await nextTick()
    expect(retries.value).toBe(1)
    expect(state.value).toBe('ready')
    expect(wrapper.find('.rows').text()).toBe('Проект Альфа')

    // Slow refresh keeps existing rows visible
    refreshing.value = true
    await nextTick()
    expect(wrapper.find('.fx-surface').attributes('aria-busy')).toBe('true')
    expect(wrapper.find('.rows').text()).toBe('Проект Альфа')
    expect(wrapper.find('.fx-surface__progress').exists()).toBe(true)
  })

  it('clears hidden selection on filter change and prevents stale responses from overwriting fresh data', async () => {
    type Row = { id: string; name: string; status: string; owner: string }
    const makeRows = (count: number): Row[] => Array.from({ length: count }, (_, i) => ({
      id: `row-${i + 1}`,
      name: i === 0 ? 'Очень_длинное_имя_проекта_'.repeat(4) : `Элемент ${i + 1}`,
      status: i % 2 === 0 ? 'Активен' : 'В архиве',
      owner: 'Анна',
    }))

    let requestSeq = 0
    const pending = new Map<number, (rows: Row[]) => void>()

    const ListHarness = defineComponent({
      setup() {
        const search = ref('')
        const statusFilter = ref<'all' | 'active'>('all')
        const page = ref(1)
        const view = ref('list')
        const rows = ref<Row[]>(makeRows(100))
        const selected = ref<string[]>([])
        const loading = ref(false)
        const error = ref('')
        const activeFilterCount = computed(() =>
          (statusFilter.value !== 'all' ? 1 : 0) + (search.value.trim() ? 1 : 0),
        )
        const pageRows = computed(() => rows.value.slice((page.value - 1) * 20, page.value * 20))

        function fetchList() {
          const id = ++requestSeq
          loading.value = true
          error.value = ''
          return new Promise<void>((resolve) => {
            pending.set(id, (data) => {
              // Stale response guard: ignore any response superseded by a newer request.
              if (id !== requestSeq) {
                resolve()
                return
              }
              rows.value = data
              loading.value = false
              resolve()
            })
          })
        }

        // Changing filters/search immediately clears hidden selection.
        watch([search, statusFilter], () => {
          selected.value = []
          page.value = 1
        }, { flush: 'sync' })

        return {
          search,
          statusFilter,
          page,
          view,
          rows,
          pageRows,
          selected,
          loading,
          error,
          activeFilterCount,
          fetchList,
        }
      },
      render() {
        const surfaceState = this.error
          ? 'error'
          : this.loading && !this.rows.length
            ? 'pending'
            : !this.rows.length
              ? 'empty'
              : 'ready'

        return h(NConfigProvider, null, {
          default: () => h(FxSurface, {
            state: surfaceState,
            refreshing: this.loading && this.rows.length > 0,
            label: 'Единый список',
            onRetry: () => void this.fetchList(),
          }, {
            toolbar: () => h('div', { class: 'unified-toolbar' }, [
              h(FxSearchInput, {
                modelValue: this.search,
                'onUpdate:modelValue': (v: string) => { this.search = v },
                placeholder: 'Поиск',
              }),
              h('button', {
                class: 'mobile-filters-btn',
                onClick: () => { this.statusFilter = this.statusFilter === 'all' ? 'active' : 'all' },
              }, `Фильтры (${this.activeFilterCount})`),
              h(FxViewBar, {
                modelValue: this.view,
                'onUpdate:modelValue': (v: string) => { this.view = v },
                label: 'Вид',
                options: [
                  { id: 'list', label: 'Список', icon: 'list' },
                  { id: 'grid', label: 'Плитка', icon: 'grid' },
                ],
              }),
              h(FxSelectionBar, {
                count: this.selected.length,
                label: 'Выбрано',
                actions: [{ id: 'archive', label: 'В архив' }],
                onClear: () => { this.selected = [] },
              }, {
                idle: () => h('button', { class: 'create-btn' }, 'Создать'),
              }),
            ]),
            empty: () => h(FxEmptyState, {
              variant: this.activeFilterCount > 0 ? 'search' : 'default',
              title: this.activeFilterCount > 0 ? 'Ничего не найдено' : 'Записей пока нет',
              resetLabel: this.activeFilterCount > 0 ? 'Сбросить фильтры' : '',
              actionLabel: this.activeFilterCount === 0 ? 'Создать запись' : '',
              onReset: () => { this.search = ''; this.statusFilter = 'all' },
            }),
            default: () => h('ul', { class: 'row-list' },
              this.pageRows.map((row) => h('li', { key: row.id, class: 'row-card' }, [
                h('strong', row.name),
                h('span', { class: 'status' }, row.status),
                h('span', { class: 'owner' }, row.owner),
              ])),
            ),
            footer: () => h(FxPager, {
              modelValue: this.page,
              'onUpdate:modelValue': (p: number) => { this.page = p },
              total: this.rows.length,
              size: 20,
              loading: this.loading,
              showTotal: true,
            }),
          }),
        })
      },
    })

    const wrapper = mount(ListHarness, { global: { plugins: [vaporInteropPlugin] } })
    const vm = wrapper.vm as any

    // Initial 100 records, 20 on page 1, long name present
    expect(wrapper.findAll('.row-card')).toHaveLength(20)
    expect(wrapper.find('.row-card strong').text()).toContain('Очень_длинное_имя_проекта_')
    expect(wrapper.text()).toContain('1 из 5')

    // Next page works
    await wrapper.findAll('button').find((b) => b.text() === 'Далее')!.trigger('click')
    expect(vm.page).toBe(2)
    expect(wrapper.find('.row-card strong').text()).toBe('Элемент 21')

    // Select items then change filter -> hidden selection MUST clear immediately
    vm.selected = ['row-21', 'row-22']
    await nextTick()
    expect(wrapper.find('.fx-selection-bar').exists()).toBe(true)
    expect(wrapper.find('.create-btn').exists()).toBe(false)

    await wrapper.find('.mobile-filters-btn').trigger('click')
    await nextTick()
    expect(vm.selected).toEqual([])
    expect(vm.page).toBe(1)
    expect(wrapper.find('.fx-selection-bar').exists()).toBe(false)
    expect(wrapper.find('.create-btn').exists()).toBe(true)
    expect(wrapper.find('.mobile-filters-btn').text()).toBe('Фильтры (1)')

    // Out-of-order responses: request 1 is slower than request 2 and MUST NOT overwrite fresh data
    const r1 = vm.fetchList()
    const r2 = vm.fetchList()
    pending.get(2)!([{ id: 'fresh', name: 'Свежие данные', status: 'Активен', owner: 'Борис' }])
    await r2
    await nextTick()
    expect(wrapper.find('.row-card strong').text()).toBe('Свежие данные')
    expect(vm.loading).toBe(false)

    pending.get(1)!([{ id: 'stale', name: 'Запоздалые данные', status: 'В архиве', owner: 'Старый' }])
    await r1
    await nextTick()
    expect(wrapper.find('.row-card strong').text()).toBe('Свежие данные')

    // Empty search shows reset button and restores zero active filters
    vm.rows = []
    await nextTick()
    expect(wrapper.find('[data-variant="search"]').exists()).toBe(true)
    await wrapper.findAll('button').find((b) => b.text() === 'Сбросить фильтры')!.trigger('click')
    await nextTick()
    expect(wrapper.find('.mobile-filters-btn').text()).toBe('Фильтры (0)')
    expect(wrapper.find('[data-variant="default"]').exists()).toBe(true)
  })
})
