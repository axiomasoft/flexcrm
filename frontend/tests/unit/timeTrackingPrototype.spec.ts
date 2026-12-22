import { mount } from '@vue/test-utils'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import {
  DEMO_ANCHOR_DATE,
  TIME_PROTOTYPE_BANNER,
  TimeTrackingPrototype,
  buildIntervalPreview,
  computeEntryDuration,
  computePeriodSummary,
  createInitialDemoEntries,
  detectOverlaps,
  formatDuration,
  getWeekDates,
  splitEntryByDay,
} from '~/features/time-tracking'

describe('UI-67 time-tracking pure interval & summary helpers', () => {
  it('splits overnight entry across midnight and reconciles day/week/project totals', () => {
    const entries = createInitialDemoEntries()
    const overnight = entries.find((e) => e.id === 'te-overnight-1')!
    expect(computeEntryDuration(overnight)).toBe(115)

    const segments = splitEntryByDay(overnight)
    expect(segments).toHaveLength(2)
    expect(segments[0]).toMatchObject({
      date: '2026-12-21',
      minutes: 50,
      rangeLabel: '23:10–24:00',
      isOvernightPart: true,
    })
    expect(segments[1]).toMatchObject({
      date: '2026-12-22',
      minutes: 65,
      rangeLabel: '00:00–01:05',
      isOvernightPart: true,
    })

    const weekDates = getWeekDates(DEMO_ANCHOR_DATE)
    const summary = computePeriodSummary(entries, weekDates)

    const daysSum = summary.days.reduce((acc, d) => acc + d.totalMinutes, 0)
    const projectsSum = summary.projects.reduce((acc, p) => acc + p.totalMinutes, 0)
    expect(summary.weekTotalMinutes).toBe(820)
    expect(daysSum).toBe(summary.weekTotalMinutes)
    expect(projectsSum).toBe(summary.weekTotalMinutes)
    expect(summary.weekOverlapMinutes).toBe(30)
    expect(summary.weekEffectiveMinutes).toBe(790)

    expect(summary.overlapEntryCount).toBe(2)
    expect(summary.overnightEntryCount).toBe(1)
    expect(summary.missedStopCount).toBe(1)
    expect(summary.cancelledCount).toBe(1)
    expect(summary.confirmedCount).toBe(7)
  })

  it('detects overlapping intervals accurately and ignores cancelled or missed-stop entries', () => {
    const entries = createInitialDemoEntries()
    const overlaps = detectOverlaps(entries)

    expect(overlaps.get('te-overlap-a')).toEqual({
      withIds: ['te-overlap-b'],
      overlapMinutes: 30,
    })
    expect(overlaps.get('te-overlap-b')).toEqual({
      withIds: ['te-overlap-a'],
      overlapMinutes: 30,
    })
    expect(overlaps.has('te-missed-1')).toBe(false)
    expect(overlaps.has('te-fri-1')).toBe(false)
  })

  it('builds honest preview for valid, overnight, overlapping and zero-length intervals', () => {
    const entries = createInitialDemoEntries()
    const weekDates = getWeekDates(DEMO_ANCHOR_DATE)

    const zero = buildIntervalPreview({
      entries,
      weekDates,
      date: '2026-12-22',
      startTime: '15:00',
      endTime: '15:00',
      crossesMidnight: false,
    })
    expect(zero.valid).toBe(false)
    expect(zero.error).toContain('совпадают')

    const overnight = buildIntervalPreview({
      entries,
      weekDates,
      date: '2026-12-22',
      startTime: '23:30',
      endTime: '00:45',
      crossesMidnight: false,
    })
    expect(overnight.valid).toBe(true)
    expect(overnight.spansMidnight).toBe(true)
    expect(overnight.durationMinutes).toBe(75)
    expect(overnight.segments).toHaveLength(2)
    expect(overnight.dayAfterMinutes - overnight.dayBeforeMinutes).toBe(30)
    expect(overnight.weekAfterMinutes - overnight.weekBeforeMinutes).toBe(75)

    const overlap = buildIntervalPreview({
      entries,
      weekDates,
      date: '2026-12-22',
      startTime: '11:00',
      endTime: '12:30',
      crossesMidnight: false,
    })
    expect(overlap.valid).toBe(true)
    expect(overlap.overlapWithIds).toEqual(expect.arrayContaining(['te-overlap-a', 'te-overlap-b']))
    expect(overlap.overlapMinutes).toBeGreaterThan(0)
  })
})

describe('UI-67 TimeTrackingPrototype component', () => {
  let fetchSpy: ReturnType<typeof vi.fn>

  beforeEach(() => {
    fetchSpy = vi.fn(() => {
      throw new Error('fetch must not be called in UI-67 prototype')
    })
    vi.stubGlobal('fetch', fetchSpy)
  })

  afterEach(() => {
    vi.useRealTimers()
    vi.unstubAllGlobals()
  })

  it('displays explicit prototype banner, verification scenarios and makes 0 fetch calls', async () => {
    const wrapper = mount(TimeTrackingPrototype)

    const banner = wrapper.find('[data-testid="time-prototype-banner"]')
    expect(banner.exists()).toBe(true)
    expect(banner.text()).toContain(TIME_PROTOTYPE_BANNER)
    expect(wrapper.find('[data-testid="time-network-badge"]').text()).toContain('0 API-запросов')

    // All three required verification scenarios are immediately visible
    expect(wrapper.find('[data-testid="time-badge-overlap-te-overlap-a"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="time-badge-overlap-te-overlap-b"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="time-badge-overnight-te-overnight-1"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="time-badge-missed-te-missed-1"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="time-missed-stop-banner"]').exists()).toBe(true)

    // Reconciled KPI total matches project summary footer
    expect(wrapper.find('[data-testid="time-week-total"]').text()).toBe(
      wrapper.find('[data-testid="time-project-total"]').text(),
    )
    expect(wrapper.find('[data-testid="time-week-total"]').text()).toBe(formatDuration(820))

    // Day/Week toggle and filters
    await wrapper.find('[data-testid="time-view-day"]').trigger('click')
    expect(wrapper.find('[data-testid="time-entry-te-wed-1"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="time-entry-te-overlap-a"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="time-entry-te-overnight-1"]').exists()).toBe(true)

    await wrapper.find('[data-testid="time-view-week"]').trigger('click')
    await wrapper.find('[data-testid="time-filter-issues"]').trigger('click')
    expect(wrapper.find('[data-testid="time-entry-te-wed-1"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="time-entry-te-missed-1"]').exists()).toBe(true)

    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('previews manual entry accurately and updates totals locally after submit', async () => {
    const wrapper = mount(TimeTrackingPrototype)

    await wrapper.find('[data-testid="time-manual-date"]').setValue('2026-12-22')
    await wrapper.find('[data-testid="time-manual-start"]').setValue('15:00')
    await wrapper.find('[data-testid="time-manual-end"]').setValue('16:30')
    await wrapper.find('[data-testid="time-manual-note"]').setValue('Локальная проверка предпросмотра')

    expect(wrapper.find('[data-testid="time-manual-preview-duration"]').text()).toBe(formatDuration(90))
    const previewWeekText = wrapper.find('[data-testid="time-manual-preview-week-total"]').text()
    expect(previewWeekText).toContain(formatDuration(820))
    expect(previewWeekText).toContain(formatDuration(910))

    await wrapper.find('[data-testid="time-manual-form"]').trigger('submit')

    expect(wrapper.find('[data-testid="time-week-total"]').text()).toBe(formatDuration(910))
    expect(wrapper.find('[data-testid="time-project-total"]').text()).toBe(formatDuration(910))
    expect(wrapper.find('[data-testid="time-notice"]').text()).toContain('Реальные задачи не изменены')
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('runs local demo timer without starting real tracking and saves elapsed entry locally', async () => {
    vi.useFakeTimers()
    const wrapper = mount(TimeTrackingPrototype)

    expect(wrapper.find('[data-testid="time-timer-display"]').text()).toBe('00:00:00')
    await wrapper.find('[data-testid="time-timer-start"]').trigger('click')
    await vi.advanceTimersByTimeAsync(125_000)

    expect(wrapper.find('[data-testid="time-timer-display"]').text()).toBe('00:02:05')
    await wrapper.find('[data-testid="time-timer-pause"]').trigger('click')
    await wrapper.find('[data-testid="time-timer-save"]').trigger('click')

    expect(wrapper.find('[data-testid="time-timer-display"]').text()).toBe('00:00:00')
    expect(wrapper.find('[data-testid="time-week-total"]').text()).toBe(formatDuration(822))
    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })

  it('closes missed stop with reason and supports local edit, cancel and restore', async () => {
    const wrapper = mount(TimeTrackingPrototype)

    // Close missed stop interval (14:00 -> 16:00 = 120 min)
    await wrapper.find('[data-testid="time-fix-missed-stop"]').trigger('click')
    expect(wrapper.find('[data-testid="time-edit-panel"]').exists()).toBe(true)
    await wrapper.find('[data-testid="time-edit-end"]').setValue('16:00')
    await wrapper.find('[data-testid="time-edit-reason"]').setValue('   ')
    await wrapper.find('[data-testid="time-edit-save"]').trigger('click')
    expect(wrapper.find('[data-testid="time-edit-error"]').text()).toContain('причину')

    await wrapper.find('[data-testid="time-edit-reason"]').setValue('Забыл нажать стоп в 16:00')
    await wrapper.find('[data-testid="time-edit-save"]').trigger('click')

    expect(wrapper.find('[data-testid="time-edit-panel"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="time-missed-stop-banner"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="time-entry-duration-te-missed-1"]').text()).toBe(formatDuration(120))
    expect(wrapper.find('[data-testid="time-entry-diff-te-missed-1"]').text()).toContain('Забыл нажать стоп в 16:00')
    expect(wrapper.find('[data-testid="time-week-total"]').text()).toBe(formatDuration(940))

    // Cancel te-wed-1 (150 min) -> total drops to 790 min
    await wrapper.find('[data-testid="time-cancel-btn-te-wed-1"]').trigger('click')
    await wrapper.find('[data-testid="time-cancel-reason-te-wed-1"]').setValue('Тестовая отмена')
    await wrapper.find('[data-testid="time-cancel-submit-te-wed-1"]').trigger('click')
    expect(wrapper.find('[data-testid="time-week-total"]').text()).toBe(formatDuration(790))
    expect(wrapper.find('[data-testid="time-project-total"]').text()).toBe(formatDuration(790))

    // Restore te-wed-1 -> total returns to 940 min
    await wrapper.find('[data-testid="time-restore-btn-te-wed-1"]').trigger('click')
    expect(wrapper.find('[data-testid="time-week-total"]').text()).toBe(formatDuration(940))

    // Reset demo restores seed state
    await wrapper.find('[data-testid="time-reset-demo"]').trigger('click')
    expect(wrapper.find('[data-testid="time-week-total"]').text()).toBe(formatDuration(820))
    expect(wrapper.find('[data-testid="time-missed-stop-banner"]').exists()).toBe(true)

    expect(fetchSpy).toHaveBeenCalledTimes(0)
  })
})
