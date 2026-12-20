import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { openStaticSpa } from './staticSpa.mjs'
import { responses as baseResponses } from './workspaceFixture.mjs'

const TZ = 'Europe/Astrakhan'
const CAL_ID = '00000000-0000-4000-8000-000000000010'
const RES_ID = '00000000-0000-4000-8000-000000000040'
const RES_CAL_ID = '00000000-0000-4000-8000-000000000041'
const EVENT_ID = '00000000-0000-4000-8000-000000000050'
const TASK_ID = '00000000-0000-4000-8000-000000000060'
const REM_TASK_ID = '00000000-0000-4000-8000-000000000070'
const REM_LOST_ID = '00000000-0000-4000-8000-000000000071'

const recorded = {
  createEvent: [],
  updateEvent: [],
  rsvp: [],
  createReminder: [],
  cancelReminder: [],
  freeBusy: [],
}

let eventState = {
  id: EVENT_ID,
  calendar_id: CAL_ID,
  title: 'Еженедельная планёрка',
  description: 'Синхронизация команды',
  starts_at: '2026-12-17T10:00:00+04:00',
  ends_at: '2026-12-17T11:00:00+04:00',
  dtstart_local: '2026-12-17T10:00:00',
  timezone: TZ,
  duration_seconds: 3600,
  status: 'confirmed',
  visibility: 'public',
  transparency: 'opaque',
  attendees: [],
  resource_id: RES_ID,
  version: 3,
  rrule: 'FREQ=WEEKLY;BYDAY=TH',
  recurrence_id: '2026-12-17T10:00:00+04:00',
  discussion_status: 'failed',
  my_partstat: 'tentative',
}

let remindersState = [
  {
    id: REM_LOST_ID,
    source: { type: 'task', id: '00000000-0000-4000-8000-000000000099' },
    sourceTitle: 'СЕКРЕТНАЯ ЗАДАЧА',
    sourceAccessible: false,
    tzid: TZ,
    fireAt: '2026-12-17T15:00:00+04:00',
    offsetMinutes: 30,
    state: 'scheduled',
    version: 2,
  },
]

let failCreateConflictOnce = true

const responses = {
  ...baseResponses,
  'api/v1/ui/bootstrap': {
    ...baseResponses['api/v1/ui/bootstrap'],
    navigation: {
      default_route: '/work/calendar',
      sidebar: [{ id: 'calendar', label: 'Календарь', route: '/work/calendar', icon: 'calendar' }],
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
  'api/v1/calendar/resources': [
    {
      id: RES_ID,
      calendar_id: RES_CAL_ID,
      kind: 'meeting_room',
      code: 'ROOM-A',
      name: 'Переговорная А',
      capacity: 8,
    },
  ],
  'api/v1/calendar/free-busy': (request) => {
    recorded.freeBusy.push(request.url())
    return {
      [RES_CAL_ID]: [
        { slot: '[2026-12-17 10:00:00+04,2026-12-17 11:00:00+04)', transparency: 'opaque', status: 'confirmed' },
      ],
    }
  },
  'api/v1/calendar/workspace-window': () => ({
    sources: {
      calendar: {
        state: 'ready',
        items: [
          {
            id: EVENT_ID,
            source: 'calendar',
            owner: 'calendar',
            kind: 'event',
            entityId: EVENT_ID,
            instanceKey: '2026-12-17T10:00:00+04:00',
            title: eventState.title,
            start: eventState.starts_at,
            end: eventState.ends_at,
            tzid: TZ,
            eventTimezone: TZ,
            busy: true,
            visibility: 'public',
            version: eventState.version,
            calendarId: CAL_ID,
            allowedActions: ['edit'],
          },
        ],
        nextCursor: null,
      },
      tasks: { state: 'ready', items: [], nextCursor: null },
      projects: { state: 'ready', items: [], nextCursor: null },
    },
    partial: false,
  }),
  'api/v1/calendar/events': (request) => {
    if (request.method() === 'POST') {
      const body = JSON.parse(request.postData() || '{}')
      const key = request.headers()['idempotency-key']
      recorded.createEvent.push({ key, body })
      assert.ok(key && /^[!-~]{1,128}$/.test(key), 'Idempotency-Key required on createEvent')
      if (failCreateConflictOnce) {
        failCreateConflictOnce = false
        return {
          __status: 409,
          type: 'https://flexcrm.local/problems/resource-conflict',
          title: 'Переговорная занята в выбранное время',
          status: 409,
          error_code: 'resource_booking_conflict',
        }
      }
      return {
        __status: 201,
        ...eventState,
        id: '00000000-0000-4000-8000-000000000051',
        title: body.title,
        version: 1,
        discussion_status: 'ready',
      }
    }
    return []
  },
  [`api/v1/calendar/events/${EVENT_ID}`]: (request) => {
    if (request.method() === 'GET') {
      return { ...eventState }
    }
    if (request.method() === 'PATCH') {
      const body = JSON.parse(request.postData() || '{}')
      const key = request.headers()['idempotency-key']
      recorded.updateEvent.push({ key, body })
      assert.ok(key && /^[!-~]{1,128}$/.test(key), 'Idempotency-Key required on updateEvent')
      eventState = { ...eventState, ...body, version: eventState.version + 1 }
      return { ...eventState }
    }
    return { __status: 204 }
  },
  [`api/v1/calendar/events/${EVENT_ID}/rsvp`]: (request) => {
    const body = JSON.parse(request.postData() || '{}')
    const key = request.headers()['idempotency-key']
    recorded.rsvp.push({ key, body })
    assert.ok(key && /^[!-~]{1,128}$/.test(key), 'Idempotency-Key required on RSVP')
    assert.equal(body.version, eventState.version, 'RSVP must include event version')
    eventState = { ...eventState, my_partstat: body.partstat }
    return { __status: 204 }
  },
  'api/v1/calendar/personal-reminders': (request) => {
    if (request.method() === 'GET') {
      return { items: [...remindersState], nextCursor: null }
    }
    if (request.method() === 'POST') {
      const body = JSON.parse(request.postData() || '{}')
      const key = request.headers()['idempotency-key']
      recorded.createReminder.push({ key, body })
      assert.ok(key && /^[!-~]{1,128}$/.test(key), 'Idempotency-Key required on createReminder')
      const created = {
        id: REM_TASK_ID,
        source: body.source ?? null,
        sourceTitle: body.source ? 'Подготовить отчёт' : null,
        sourceAccessible: true,
        tzid: body.tzid,
        fireAt: body.remindAt ?? '2026-12-17T16:45:00+04:00',
        offsetMinutes: body.offsetMinutes ?? null,
        state: 'scheduled',
        version: 1,
      }
      remindersState = [...remindersState, created]
      return { __status: 201, ...created }
    }
    return { items: [], nextCursor: null }
  },
  [`api/v1/calendar/personal-reminders/${REM_LOST_ID}`]: (request) => {
    if (request.method() === 'DELETE') {
      const url = new URL(request.url())
      const key = request.headers()['idempotency-key']
      const expectedVersion = Number(url.searchParams.get('expectedVersion'))
      recorded.cancelReminder.push({ key, expectedVersion })
      assert.ok(key && /^[!-~]{1,128}$/.test(key), 'Idempotency-Key required on cancelReminder')
      assert.equal(expectedVersion, 2, 'cancelReminder must pass expectedVersion')
      remindersState = remindersState.filter((r) => r.id !== REM_LOST_ID)
      return { __status: 204 }
    }
    return { __status: 404 }
  },
}

function attachMockRoutes(page) {
  return page.route('**/api/v1/**', async (route) => {
    const request = route.request()
    const url = new URL(request.url())
    const key = url.pathname.replace(/^\/+/, '')
    const handler = responses[key]
    if (!handler) return route.continue()
    const result = typeof handler === 'function' ? handler(request) : handler
    if (result && typeof result === 'object' && '__status' in result) {
      const { __status, ...payload } = result
      if (__status === 204) {
        return route.fulfill({ status: 204, body: '' })
      }
      return route.fulfill({
        status: __status,
        contentType: __status >= 400 ? 'application/problem+json' : 'application/json',
        body: JSON.stringify(payload),
      })
    }
    return route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(result),
    })
  })
}

const browser = await chromium.launch()
try {
  const { page, errors } = await openStaticSpa(browser, responses)
  await attachMockRoutes(page)
  await page.setViewportSize({ width: 1440, height: 900 })
  await page.goto('/work/calendar?view=month&date=2026-12-17&tzid=' + encodeURIComponent(TZ))

  // Wait for calendar screen & reminders layer
  await page.locator('[data-calendar-view="month"]').waitFor()
  await page.locator('[data-layer-reminders]').waitFor()

  // Lost reminder source title MUST NOT leak in calendar view
  const bodyInitial = await page.locator('body').innerText()
  assert.equal(bodyInitial.includes('СЕКРЕТНАЯ ЗАДАЧА'), false, 'Revoked reminder sourceTitle leaked!')

  // 1. Open quick EventEditor via Create button (width <= 560px)
  const createBtn = page.locator('[data-create-event]')
  await createBtn.focus()
  await createBtn.click()
  const editorRoot = page.locator('[data-editor-mode="quick"]')
  await editorRoot.waitFor()
  const quickWidth = await page.locator('.n-modal').evaluate((el) => el.getBoundingClientRect().width)
  assert.ok(quickWidth <= 560, `Quick form must be <=560px, got ${quickWidth}`)

  // Fill draft in quick form
  const titleInput = page.locator('[data-field="title"] input').first()
  await titleInput.fill('Встреча по проекту X')
  await page.locator('[data-field="start_date"]').fill('2026-12-17')
  await page.locator('[data-field="start_time"]').fill('10:00')

  // Expand to full form and verify ZERO draft loss
  await page.locator('[data-expand-full]').click()
  await page.locator('[data-editor-mode="full"]').waitFor()
  assert.equal(await titleInput.inputValue(), 'Встреча по проекту X', 'Title lost on quick->full expand')
  assert.equal(await page.locator('[data-field="start_date"]').inputValue(), '2026-12-17', 'Date lost on expand')
  assert.equal(await page.locator('[data-field="start_time"]').inputValue(), '10:00', 'Time lost on expand')

  // 2. Submit -> 409 resource conflict preserves draft and shows conflict banner
  await page.locator('[data-submit-event]').click()
  await page.locator('[data-conflict-banner]').waitFor()
  assert.equal(await titleInput.inputValue(), 'Встреча по проекту X', 'Draft title must survive 409 conflict')
  assert.equal(await page.locator('[data-field="start_date"]').inputValue(), '2026-12-17', 'Draft date must survive 409')

  // Close with Escape and verify focus returns to Create button
  await page.keyboard.press('Escape')
  await page.locator('[data-editor-mode]').waitFor({ state: 'hidden' })
  await page.waitForFunction(() => document.activeElement?.hasAttribute('data-create-event'))

  // 3. Open existing recurring event -> check discussion_status, scope, RSVP with K + version
  const eventTrigger = page.locator(`[data-date="2026-12-17"] [data-item-id="${EVENT_ID}"]`).first()
  await eventTrigger.focus()
  await eventTrigger.click()
  await page.locator('[data-discussion-status][data-discussion-state="failed"]').waitFor()
  await page.locator('[data-scope-section]').waitFor()
  await page.locator('[data-rsvp="accepted"]').click()
  await page.waitForFunction(() => document.querySelector('[data-rsvp-section]')?.textContent?.includes('accepted'))
  assert.equal(recorded.rsvp.length, 1, 'Expected RSVP POST request')
  assert.equal(recorded.rsvp[0].body.partstat, 'accepted')
  assert.equal(recorded.rsvp[0].body.version, 3)

  // Close via Escape and verify focus restored to event button
  await page.keyboard.press('Escape')
  await page.locator('[data-editor-mode]').waitFor({ state: 'hidden' })
  await page.waitForFunction((id) => document.activeElement?.getAttribute('data-item-id') === id, EVENT_ID)

  // 4. Open reminders tab -> verify lost source badge + cancel reminder, then create task-linked relative reminder
  await page.locator('[data-open-reminders]').click()
  await page.locator('[data-reminders-section]').waitFor()
  const lostRow = page.locator(`[data-reminder-id="${REM_LOST_ID}"]`)
  await lostRow.waitFor()
  assert.equal(await lostRow.locator('[data-source-revoked]').count(), 1, 'Lost source badge required')
  assert.equal((await lostRow.innerText()).includes('СЕКРЕТНАЯ ЗАДАЧА'), false, 'Revoked title must be hidden')

  // Cancel reminder despite lost source access
  await page.locator(`[data-cancel-reminder="${REM_LOST_ID}"]`).click()
  await lostRow.waitFor({ state: 'hidden' })
  assert.equal(recorded.cancelReminder.length, 1, 'Expected DELETE reminder call')

  // Create relative reminder linked to task
  await page.locator('[data-rem-source-type]').click()
  await page.getByText('Задача', { exact: true }).last().click()
  await page.locator('[data-rem-source-id] input').first().fill(TASK_ID)
  await page.locator('[data-rem-mode-switch]').click()
  await page.locator('[data-rem-offset] input').first().fill('15')
  await page.locator('[data-submit-reminder]').click()
  await page.locator(`[data-reminder-id="${REM_TASK_ID}"]`).waitFor()
  assert.equal(recorded.createReminder.length, 1, 'Expected POST reminder call')
  assert.equal(recorded.createReminder[0].body.source?.type, 'task')
  assert.equal(recorded.createReminder[0].body.source?.id, TASK_ID)
  assert.equal(recorded.createReminder[0].body.offsetMinutes, 15)

  assert.deepEqual(errors, [], `Page errors: ${errors.join('; ')}`)
  console.log('F4.2 calendar EventEditor e2e passed')
} finally {
  await browser.close()
}
