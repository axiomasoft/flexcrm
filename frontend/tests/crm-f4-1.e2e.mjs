import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { openStaticSpa } from './staticSpa.mjs'
import { responses as baseResponses } from './workspaceFixture.mjs'

const TZ = 'Europe/Astrakhan'
const CAL_ID = '00000000-0000-4000-8000-000000000010'
const EVENT_MEETING = '00000000-0000-4000-8000-000000000011'
const EVENT_BUSY = '00000000-0000-4000-8000-000000000012'
const EVENT_BOUNDARY_END = '00000000-0000-4000-8000-000000000013'
const EVENT_CROSS_MIDNIGHT = '00000000-0000-4000-8000-000000000014'
const TASK_OVERDUE = '00000000-0000-4000-8000-000000000021'
const TASK_DUE = '00000000-0000-4000-8000-000000000022'
const PROJECT_BOUNDS = '00000000-0000-4000-8000-000000000031'
const TASKS_RETRY_CURSOR = 'cursor-tasks-retry-1'

const calendarItems = [
  {
    id: EVENT_MEETING,
    source: 'calendar',
    kind: 'event',
    title: 'Планирование спринта',
    start: '2026-12-17T10:00:00+04:00',
    end: '2026-12-17T11:00:00+04:00',
    tzid: TZ,
    busy: true,
    visibility: 'public',
    version: 3,
    calendarId: CAL_ID,
    allowedActions: ['open'],
  },
  {
    id: EVENT_BUSY,
    source: 'calendar',
    kind: 'busy_block',
    title: 'СЕКРЕТНОЕ НАЗВАНИЕ',
    start: '2026-12-17T14:00:00+04:00',
    end: '2026-12-17T15:00:00+04:00',
    tzid: TZ,
    busy: true,
    busyOnly: true,
    visibility: 'private',
    version: 1,
    calendarId: CAL_ID,
    allowedActions: ['edit'],
  },
  {
    id: EVENT_BOUNDARY_END,
    source: 'calendar',
    kind: 'event',
    title: 'Завершается в полночь 1 декабря',
    start: '2026-11-30T23:00:00+04:00',
    end: '2026-12-01T00:00:00+04:00',
    tzid: TZ,
    busy: true,
    visibility: 'public',
    version: 1,
    calendarId: CAL_ID,
  },
  {
    id: EVENT_CROSS_MIDNIGHT,
    source: 'calendar',
    kind: 'event',
    title: 'Ночной релиз',
    start: '2026-12-31T23:30:00+04:00',
    end: '2027-01-01T00:30:00+04:00',
    tzid: TZ,
    busy: true,
    visibility: 'public',
    version: 2,
    calendarId: CAL_ID,
  },
]

const recoveredTasks = [
  {
    id: TASK_OVERDUE,
    source: 'tasks',
    kind: 'task_due',
    ownerId: TASK_OVERDUE,
    ownerKind: 'task',
    title: 'Закрыть квартальный акт',
    start: '2026-12-10T18:00:00+04:00',
    end: null,
    tzid: TZ,
    busy: true, // Intentionally true in fixture: UI must NOT treat tasks as Calendar occupancy
    overdue: true,
    version: 4,
  },
  {
    id: TASK_DUE,
    source: 'tasks',
    kind: 'task_due',
    ownerId: TASK_DUE,
    ownerKind: 'task',
    title: 'Согласовать макет',
    start: '2026-12-17T17:00:00+04:00',
    end: null,
    tzid: TZ,
    busy: false,
    overdue: false,
    version: 1,
  },
]

const projectItems = [
  {
    id: PROJECT_BOUNDS,
    source: 'projects',
    kind: 'project_span',
    entityId: PROJECT_BOUNDS,
    owner: 'projects',
    title: 'Запуск портала Q4',
    start: '2026-12-17T00:00:00+04:00',
    end: '2026-12-19T00:00:00+04:00',
    startsOn: '2026-12-17',
    endsOn: '2026-12-18',
    tzid: TZ,
    allDay: true,
    busy: false,
    version: 2,
    allowedActions: ['open_owner'],
  },
]

const windowRequests = []
let tasksFailedOnce = true

const responses = {
  ...baseResponses,
  'api/v1/ui/bootstrap': {
    ...baseResponses['api/v1/ui/bootstrap'],
    navigation: {
      default_route: '/work/calendar',
      sidebar: [
        { id: 'calendar', label: 'Календарь', route: '/work/calendar', icon: 'calendar' },
      ],
    },
  },
  'api/v1/calendars': [
    {
      id: CAL_ID,
      name: 'Рабочий календарь',
      kind: 'personal',
      is_default: true,
      company_default_acl: 'view_busy',
    },
  ],
  'api/v1/calendar/workspace-window': (request) => {
    const url = new URL(request.url())
    const sources = url.searchParams.getAll('sources[]')
    const tasksCursor = url.searchParams.get('cursors[tasks]')
    windowRequests.push({
      sources,
      tasksCursor,
      start: url.searchParams.get('start'),
      end: url.searchParams.get('end'),
      tzid: url.searchParams.get('tzid'),
      company: request.headers()['flexcrm-company-id'],
      role: request.headers()['flexcrm-active-role'],
    })

    // Retry request targeting only tasks with its own cursor
    if (sources.length === 1 && sources[0] === 'tasks' && tasksCursor === TASKS_RETRY_CURSOR) {
      tasksFailedOnce = false
      return {
        sources: {
          tasks: {
            state: 'ready',
            items: recoveredTasks,
            nextCursor: null,
            retryable: false,
          },
        },
        partial: false,
      }
    }

    return {
      sources: {
        calendar: {
          state: 'ready',
          items: calendarItems,
          nextCursor: null,
        },
        tasks: tasksFailedOnce
          ? {
              state: 'timeout',
              items: [],
              nextCursor: TASKS_RETRY_CURSOR,
              retryable: true,
              error: 'timeout',
            }
          : {
              state: 'ready',
              items: recoveredTasks,
              nextCursor: null,
            },
        projects: {
          state: 'ready',
          items: projectItems,
          nextCursor: null,
        },
      },
      partial: tasksFailedOnce,
    }
  },
}

const browser = await chromium.launch()
try {
  // 1. Desktop flow
  const { page, errors } = await openStaticSpa(browser, responses)
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.goto('/work/calendar?view=month&date=2026-12-17&tzid=' + encodeURIComponent(TZ))

  // Header & month view loaded
  await page.locator('[data-calendar-view="month"]').waitFor()
  await page.getByText('Планирование спринта').first().waitFor()

  // Context headers sent
  assert.ok(windowRequests.length >= 1, 'Expected workspace-window request')
  assert.equal(windowRequests[0].company, 'c')
  assert.equal(windowRequests[0].role, 'r')

  // Partial failure banner for Tasks shown while Calendar and Projects are visible
  const tasksBanner = page.locator('[data-layer-error="tasks"]')
  await tasksBanner.waitFor()
  assert.equal(await page.locator('[data-item-id="' + EVENT_MEETING + '"]').count() > 0, true)
  assert.equal(await page.locator('[data-item-id="' + PROJECT_BOUNDS + '"]').count() > 0, true)

  // Busy-only private event does NOT leak private title
  const busyEl = page.locator(`[data-item-id="${EVENT_BUSY}"]`).first()
  await busyEl.waitFor()
  assert.equal(await busyEl.getAttribute('data-item-busy-only'), 'true')
  const bodyTextBefore = await page.locator('body').innerText()
  assert.equal(bodyTextBefore.includes('СЕКРЕТНОЕ НАЗВАНИЕ'), false, 'Private event title leaked!')
  assert.ok((await busyEl.innerText()).includes('Занято'))

  // Month boundary: event ending at 2026-12-01T00:00:00+04:00 is on 2026-11-30 and NOT on 2026-12-01
  assert.equal(
    await page.locator(`[data-date="2026-11-30"] [data-item-id="${EVENT_BOUNDARY_END}"]`).count(),
    1,
    'Boundary event should appear on 2026-11-30',
  )
  assert.equal(
    await page.locator(`[data-date="2026-12-01"] [data-item-id="${EVENT_BOUNDARY_END}"]`).count(),
    0,
    'Boundary event must not duplicate onto 2026-12-01',
  )

  // Midnight-crossing event appears on BOTH 2026-12-31 and 2027-01-01 (no duplicate within same day)
  assert.equal(
    await page.locator(`[data-date="2026-12-31"] [data-item-id="${EVENT_CROSS_MIDNIGHT}"]`).count(),
    1,
    'Midnight-crossing event should appear once on 2026-12-31',
  )
  assert.equal(
    await page.locator(`[data-date="2027-01-01"] [data-item-id="${EVENT_CROSS_MIDNIGHT}"]`).count(),
    1,
    'Midnight-crossing event should appear once on 2027-01-01',
  )

  // Retry ONLY the failed Tasks layer with its own cursor
  await page.locator('[data-retry-source="tasks"]').click()
  await tasksBanner.waitFor({ state: 'hidden' })
  const retryReq = windowRequests.find((r) => r.sources.length === 1 && r.sources[0] === 'tasks')
  assert.ok(retryReq, 'Expected single-layer retry request for tasks')
  assert.equal(retryReq.tasksCursor, TASKS_RETRY_CURSOR, 'Retry must pass tasks own cursor')

  // Overdue task is rendered distinctly
  const overdueEl = page.locator(`[data-item-id="${TASK_OVERDUE}"]`).first()
  await overdueEl.waitFor()
  assert.equal(await overdueEl.getAttribute('data-item-overdue'), 'true')
  assert.ok((await overdueEl.innerText()).includes('Просрочено'))

  // Escape closes event detail drawer and restores focus to the initiating button
  const meetingTrigger = page.locator(`[data-date="2026-12-17"] [data-item-id="${EVENT_MEETING}"]`).first()
  await meetingTrigger.focus()
  await meetingTrigger.click()
  await page.getByText('Изменение времени и состава участников выполняется в карточке предметного владельца.').waitFor()
  await page.keyboard.press('Escape')
  await page.getByText('Изменение времени и состава участников выполняется в карточке предметного владельца.').waitFor({ state: 'hidden' })
  await page.waitForFunction((id) => document.activeElement?.getAttribute('data-item-id') === id, EVENT_MEETING)

  // Switch to Agenda view and verify pinned Overdue section
  await page.getByRole('radio', { name: 'Повестка' }).click()
  await page.locator('[data-calendar-view="agenda"]').waitFor()
  await page.getByRole('region', { name: 'Просроченные сроки' }).waitFor()

  // Light / Dark theme check
  const lightBg = await page.evaluate(() => getComputedStyle(document.body).backgroundColor)
  const themeBtn = page.getByRole('button', { name: /Переключить на тёмную тему|Переключить на светлую тему|Тема: системная/ }).first()
  if (await themeBtn.count()) {
    await themeBtn.click()
    await page.waitForTimeout(100)
    const darkBg = await page.evaluate(() => getComputedStyle(document.body).backgroundColor)
    assert.notEqual(darkBg, lightBg, 'Theme switch should update computed background color')
  }

  assert.deepEqual(errors, [], `Desktop page errors: ${errors.join('; ')}`)

  // 2. Mobile viewport starts with Agenda view by default
  tasksFailedOnce = false
  const mobile = await openStaticSpa(browser, responses)
  await mobile.page.setViewportSize({ width: 390, height: 844 })
  await mobile.page.goto('/work/calendar?date=2026-12-17&tzid=' + encodeURIComponent(TZ))
  await mobile.page.locator('[data-calendar-view="agenda"]').waitFor()
  assert.deepEqual(mobile.errors, [], `Mobile page errors: ${mobile.errors.join('; ')}`)

  console.log('F4.1 calendar e2e passed')
} finally {
  await browser.close()
}
