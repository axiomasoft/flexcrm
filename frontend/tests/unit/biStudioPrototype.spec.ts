import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  BI_DATASETS,
  BI_DEMO_ROWS,
  BI_PROTOTYPE_BANNER,
  BI_WIDGETS,
  BiStudioPrototype,
  canExportDataset,
  canViewField,
  canViewWidget,
  computeWidgetView,
  filterDemoRows,
  formatMinorRub,
  parseMinorBigInt,
} from '~/features/bi-studio'

describe('UI-65 bi-studio pure calculation & RBAC helpers', () => {
  it('reconciles widget revenue, won count, avg check, margin and cost against filtered rows', () => {
    const current = filterDemoRows(BI_DEMO_ROWS, { period: '30d', team: 'all', slice: 'current' })
    const previous = filterDemoRows(BI_DEMO_ROWS, { period: '30d', team: 'all', slice: 'previous' })
    const won = current.filter((r) => r.status === 'won')

    const expectedRevenue = won.reduce((acc, r) => acc + parseMinorBigInt(r.amountMinor), 0n)
    const expectedMargin = won.reduce((acc, r) => acc + parseMinorBigInt(r.marginMinor), 0n)
    const expectedAvg = expectedRevenue / BigInt(won.length)
    const expectedCost = current.reduce((acc, r) => acc + parseMinorBigInt(r.costMinor), 0n)

    const byId = new Map(BI_WIDGETS.map((w) => [w.id, w]))
    expect(computeWidgetView(byId.get('w-revenue')!, current, previous, 'manager').rawNumericValue).toBe(expectedRevenue)
    expect(computeWidgetView(byId.get('w-won-deals')!, current, previous, 'manager').rawNumericValue).toBe(won.length)
    expect(computeWidgetView(byId.get('w-avg-check')!, current, previous, 'manager').rawNumericValue).toBe(expectedAvg)
    expect(computeWidgetView(byId.get('w-marketing-cost')!, current, previous, 'manager').rawNumericValue).toBe(expectedCost)

    const expectedMarginTenths = Number((expectedMargin * 1000n) / expectedRevenue)
    expect(computeWidgetView(byId.get('w-gross-margin')!, current, previous, 'manager').rawNumericValue).toBe(expectedMarginTenths)
  })

  it('redacts financial widgets, fields and export for employee role', () => {
    const current = filterDemoRows(BI_DEMO_ROWS, { period: '7d', team: 'all', slice: 'current' })
    const previous = filterDemoRows(BI_DEMO_ROWS, { period: '7d', team: 'all', slice: 'previous' })

    const revenueWidget = BI_WIDGETS.find((w) => w.id === 'w-revenue')!
    const wonWidget = BI_WIDGETS.find((w) => w.id === 'w-won-deals')!

    expect(canViewWidget('manager', revenueWidget)).toBe(true)
    expect(canViewWidget('employee', revenueWidget)).toBe(false)
    expect(canViewWidget('employee', wonWidget)).toBe(true)

    const restricted = computeWidgetView(revenueWidget, current, previous, 'employee')
    expect(restricted.restricted).toBe(true)
    expect(restricted.rawNumericValue).toBeNull()
    expect(restricted.series).toEqual([])
    expect(restricted.valueText).toBe('Скрыто по правам роли')

    expect(canViewField('manager', 'financial')).toBe(true)
    expect(canViewField('employee', 'financial')).toBe(false)
    expect(canViewField('employee', 'operational')).toBe(true)

    const financeDataset = BI_DATASETS.find((d) => d.id === 'ds-sales-deals')!
    const staleDataset = BI_DATASETS.find((d) => d.id === 'ds-marketing-costs')!
    const opsDataset = BI_DATASETS.find((d) => d.id === 'ds-operations-sla')!

    expect(canExportDataset('manager', financeDataset, true)).toBe(true)
    expect(canExportDataset('employee', financeDataset, true)).toBe(false)
    expect(canExportDataset('employee', staleDataset, true)).toBe(false)
    expect(canExportDataset('employee', opsDataset, true)).toBe(true)
  })

  it('formats BigInt minor rubles with space grouping', () => {
    expect(formatMinorRub(48500000n)).toBe('485\u00A0000\u00A0₽')
    expect(formatMinorRub(125050n)).toBe('1\u00A0250,50\u00A0₽')
    expect(formatMinorRub(-10000n)).toBe('−100\u00A0₽')
  })
})

describe('UI-65 BiStudioPrototype component', () => {
  let fetchSpy: ReturnType<typeof vi.fn>

  beforeEach(() => {
    fetchSpy = vi.fn(() => {
      throw new Error('fetch must not be called in UI-65 prototype')
    })
    vi.stubGlobal('fetch', fetchSpy)
  })

  afterEach(() => {
    vi.unstubAllGlobals()
  })

  it('shows explicit prototype honesty banner and makes 0 fetch calls across all interactions', async () => {
    const wrapper = mount(BiStudioPrototype)

    const banner = wrapper.find('[data-testid="bi-prototype-banner"]')
    expect(banner.exists()).toBe(true)
    expect(banner.text()).toContain(BI_PROTOTYPE_BANNER)
    expect(wrapper.find('[data-testid="bi-network-badge"]').text()).toContain('0 API-запросов')

    // Filter changes
    await wrapper.find('[data-testid="bi-filter-period"]').setValue('7d')
    await wrapper.find('[data-testid="bi-filter-team"]').setValue('sales_a')
    await wrapper.find('[data-testid="bi-filter-team"]').setValue('all')
    await wrapper.find('[data-testid="bi-filter-period"]').setValue('quarter')

    // Toggle table & drilldown & export
    await wrapper.find('[data-testid="bi-toggle-table-w-revenue"]').trigger('click')
    expect(wrapper.find('[data-testid="bi-widget-table-w-revenue"]').exists()).toBe(true)
    await wrapper.find('[data-testid="bi-drilldown-btn-w-revenue"]').trigger('click')
    await wrapper.find('[data-testid="bi-drilldown-export"]').trigger('click')

    // Switch dashboard & datasets tab
    await wrapper.find('[data-testid="bi-dashboard-ops-efficiency"]').trigger('click')
    await wrapper.find('[data-testid="bi-tab-datasets"]').trigger('click')
    await wrapper.find('[data-testid="bi-dataset-item-ds-marketing-costs"]').trigger('click')
    await wrapper.find('[data-testid="bi-dataset-export-btn"]').trigger('click')

    // Switch role to employee and attempt restricted export
    await wrapper.find('[data-testid="bi-role-employee"]').trigger('click')
    await wrapper.find('[data-testid="bi-dataset-export-btn"]').trigger('click')
    expect(wrapper.find('[data-testid="bi-notice"]').text()).toContain('запрещён')

    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('reconciles KPI revenue value with drilldown table footer sum after filtering', async () => {
    const wrapper = mount(BiStudioPrototype, {
      props: { initialRole: 'manager', initialPeriod: '30d', initialTeam: 'all' },
    })

    await wrapper.find('[data-testid="bi-filter-team"]').setValue('sales_a')
    await wrapper.find('[data-testid="bi-drilldown-btn-w-revenue"]').trigger('click')

    const kpiText = wrapper.find('[data-testid="bi-widget-value-w-revenue"]').text()
    const tableSumText = wrapper.find('[data-testid="bi-drilldown-sum-amount"]').text()
    expect(kpiText).toBe(tableSumText)

    const filteredRows = filterDemoRows(BI_DEMO_ROWS, {
      period: '30d',
      team: 'sales_a',
      slice: 'current',
    }).filter((r) => r.status === 'won')
    const expected = formatMinorRub(
      filteredRows.reduce((acc, r) => acc + parseMinorBigInt(r.amountMinor), 0n),
    )
    expect(kpiText).toBe(expected)
    expect(wrapper.findAll('[data-testid^="bi-drilldown-row-"]')).toHaveLength(filteredRows.length)

    // Same check for stale marketing cost widget
    await wrapper.find('[data-testid="bi-filter-period"]').setValue('quarter')
    await wrapper.find('[data-testid="bi-filter-team"]').setValue('all')
    await wrapper.find('[data-testid="bi-drilldown-btn-w-marketing-cost"]').trigger('click')

    expect(wrapper.find('[data-testid="bi-widget-value-w-marketing-cost"]').text()).toBe(
      wrapper.find('[data-testid="bi-drilldown-sum-cost"]').text(),
    )
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('hides all financial numbers from employee DOM including drilldown and datasets', async () => {
    const wrapper = mount(BiStudioPrototype, {
      props: { initialRole: 'manager', initialPeriod: '30d', initialTeam: 'all' },
    })

    const revenueValue = wrapper.find('[data-testid="bi-widget-value-w-revenue"]').text()
    const avgCheckValue = wrapper.find('[data-testid="bi-widget-value-w-avg-check"]').text()
    const costValue = wrapper.find('[data-testid="bi-widget-value-w-marketing-cost"]').text()

    // Open revenue drilldown as manager
    await wrapper.find('[data-testid="bi-drilldown-btn-w-revenue"]').trigger('click')
    expect(wrapper.find('[data-testid="bi-col-amount"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="bi-drilldown-panel"]').exists()).toBe(true)

    // Switch to employee -> financial widgets redacted, drilldown closed, financial values absent from DOM
    await wrapper.find('[data-testid="bi-role-employee"]').trigger('click')
    expect(wrapper.find('[data-testid="bi-drilldown-panel"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="bi-widget-restricted-w-revenue"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="bi-widget-restricted-w-avg-check"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="bi-widget-restricted-w-gross-margin"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="bi-widget-restricted-w-marketing-cost"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="bi-restricted-summary"]').text()).toContain('4')

    const employeeText = wrapper.text()
    expect(employeeText).not.toContain(revenueValue)
    expect(employeeText).not.toContain(avgCheckValue)
    expect(employeeText).not.toContain(costValue)

    // Employee can still drill into operational widget, but finance columns are omitted
    await wrapper.find('[data-testid="bi-drilldown-btn-w-won-deals"]').trigger('click')
    expect(wrapper.find('[data-testid="bi-drilldown-panel"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="bi-col-amount"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="bi-col-margin"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="bi-col-cost"]').exists()).toBe(false)

    // Attempting drilldown on restricted widget shows denial notice
    await wrapper.find('[data-testid="bi-drilldown-btn-w-revenue"]').trigger('click')
    expect(wrapper.find('[data-testid="bi-notice"]').text()).toContain('заблокирована')

    // Dataset tab reflects hidden financial fields
    await wrapper.find('[data-testid="bi-tab-datasets"]').trigger('click')
    expect(wrapper.find('[data-testid="bi-hidden-fields-badge"]').text()).toContain('2')
    expect(wrapper.find('[data-testid="bi-field-row-amount_minor"]').text()).toContain('Скрыто')
    expect(wrapper.find('[data-testid="bi-field-row-margin_minor"]').text()).toContain('Скрыто')
    expect(wrapper.find('[data-testid="bi-field-row-deal_title"]').text()).toContain('Доступно')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('clearly flags stale dataset both on widget and in datasets provenance inspector', async () => {
    const wrapper = mount(BiStudioPrototype, {
      props: { initialTab: 'dashboards', initialRole: 'manager' },
    })

    expect(wrapper.find('[data-testid="bi-stale-summary"]').text()).toContain('1')
    expect(wrapper.find('[data-testid="bi-widget-stale-w-marketing-cost"]').text()).toContain('Устарел')

    // Jump from widget provenance link straight to dataset inspector
    await wrapper.find('[data-testid="bi-provenance-link-w-marketing-cost"]').trigger('click')
    expect(wrapper.find('[data-testid="bi-datasets-panel"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="bi-dataset-detail-ds-marketing-costs"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="bi-dataset-freshness-badge"]').text()).toContain('Устарел')
    expect(wrapper.find('[data-testid="bi-dataset-stale-banner"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="bi-dataset-lineage"]').text()).toContain('Затраты на привлечение')
    expect(wrapper.find('[data-testid="bi-dataset-lineage"]').text()).toContain('Атрибутированные обращения')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })
})
