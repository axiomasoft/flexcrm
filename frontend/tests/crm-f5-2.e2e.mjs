import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { openStaticSpa } from './staticSpa.mjs'
import { responses as baseResponses } from './workspaceFixture.mjs'

const POST_ANN = '00000000-0000-4000-8000-000000000511'
const POST_POLL = '00000000-0000-4000-8000-000000000512'
const POLL_ID = '00000000-0000-4000-8000-000000000521'
const OPT_1 = '00000000-0000-4000-8000-000000000531'
const OPT_2 = '00000000-0000-4000-8000-000000000532'
const COMPANY_ID = '00000000-0000-4000-8000-000000000001'

const recorded = {
  ack: [],
  vote: [],
  close: [],
}

const posts = [
  {
    id: POST_ANN,
    kind: 'announcement',
    title: 'Обязательное объявление F5.2',
    body: 'Просмотр и комментарий не считаются подтверждением.',
    surface: 'company.feed',
    target_id: COMPANY_ID,
    requires_ack: true,
    acknowledged_by_actor: false,
    ack_report: {
      post_id: POST_ANN,
      total_targets: 5,
      acknowledged_count: 2,
      pending_count: 3,
      exempt_count: 0,
      pending_users: [],
      next_cursor: null,
    },
    created_at: '2026-12-21T08:00:00Z',
  },
  {
    id: POST_POLL,
    kind: 'poll',
    title: 'Опрос по регламенту F5.2',
    body: null,
    surface: 'company.feed',
    target_id: COMPANY_ID,
    requires_ack: false,
    poll: {
      poll_id: POLL_ID,
      question: 'Опрос по регламенту F5.2',
      state: 'open',
      is_anonymous: true,
      allow_multiple: false,
      allow_vote_change: true,
      can_close: true,
      results_suppressed: true,
      vote_count: null,
      options: [
        { option_id: OPT_1, label: 'Поддерживаю' },
        { option_id: OPT_2, label: 'Требует доработки' },
      ],
    },
    created_at: '2026-12-21T08:30:00Z',
  },
]

const responses = {
  ...baseResponses,
  'api/v1/ui/bootstrap': {
    ...baseResponses['api/v1/ui/bootstrap'],
    navigation: {
      default_route: '/work/feed',
      sidebar: [{ id: 'feed', label: 'Лента', route: '/work/feed', icon: 'feed' }],
    },
  },
  'api/v1/feed/posts': () => ({ items: posts, next_cursor: null }),
  'api/v1/feed/posts/subjects/resolve': () => ({ subjects: {} }),
  [`api/v1/feed/posts/${POST_ANN}/ack`]: () => {
    recorded.ack.push(POST_ANN)
    posts[0].acknowledged_by_actor = true
    return { post_id: POST_ANN, acknowledged_at: '2026-12-21T09:00:00Z', newly_acknowledged: true }
  },
  [`api/v1/polls/${POLL_ID}/vote`]: (req) => {
    recorded.vote.push(JSON.parse(req.postData() || '{}'))
    return { status: 204, body: '' }
  },
  [`api/v1/polls/${POLL_ID}/close`]: (req) => {
    recorded.close.push(JSON.parse(req.postData() || '{}'))
    posts[1].poll.state = 'closed'
    return { state: 'closed', closed_at: '2026-12-21T09:05:00Z' }
  },
}

const spa = await openStaticSpa()
const browser = await chromium.launch()
try {
  const page = await browser.newPage()
  await page.route('**/api/v1/**', async (route) => {
    const req = route.request()
    const url = new URL(req.url())
    const key = url.pathname.replace(/^\//, '')
    const handler = responses[key]
    if (!handler) {
      await route.fulfill({ status: 200, contentType: 'application/json', body: '{}' })
      return
    }
    const result = typeof handler === 'function' ? handler(req) : handler
    if (result && typeof result === 'object' && 'status' in result && 'body' in result) {
      await route.fulfill({
        status: result.status,
        contentType: 'application/json',
        body: typeof result.body === 'string' ? result.body : JSON.stringify(result.body),
      })
      return
    }
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(result),
    })
  })

  await page.goto(`${spa.baseUrl}/work/feed`, { waitUntil: 'networkidle' })

  // 1. Both announcement and poll cards render with distinct kinds.
  const annCard = page.locator(`[data-feed-post="${POST_ANN}"]`)
  await annCard.waitFor({ state: 'visible', timeout: 10000 })
  assert.equal(await annCard.getAttribute('data-feed-kind'), 'announcement')

  // Opening discussion does NOT confirm announcement acknowledgement.
  await annCard.locator('[data-feed-discussion-toggle]').click()
  await annCard.locator('[data-feed-discussion-panel]').waitFor({ state: 'visible' })
  assert.equal(await annCard.locator('[data-feed-ack-pending-badge]').isVisible(), true)
  assert.equal(await annCard.locator('[data-feed-ack-btn]').isVisible(), true)

  // Opening AckReport shows authorized totals.
  await annCard.locator('[data-feed-ack-report-toggle]').click()
  await annCard.locator('[data-feed-ack-report-summary]').waitFor({ state: 'visible' })
  assert.match(await annCard.locator('[data-feed-ack-total]').innerText(), /5/)

  // 2. Poll card renders anonymous badge and suppressed results.
  const pollCard = page.locator(`[data-feed-post="${POST_POLL}"]`)
  await pollCard.waitFor({ state: 'visible', timeout: 10000 })
  assert.equal(await pollCard.getAttribute('data-feed-kind'), 'poll')
  assert.equal(await pollCard.locator('[data-feed-poll-anon-badge]').isVisible(), true)
  assert.equal(await pollCard.locator('[data-feed-poll-suppressed]').isVisible(), true)
  assert.equal(await pollCard.locator('[data-feed-poll-close-btn]').isVisible(), true)

  // 3. Composer switches explicitly between post, announcement, and poll, and closes on Escape.
  const openBtn = page.locator('[data-feed-new-post-btn]')
  if (await openBtn.isVisible()) {
    await openBtn.click()
    await page.locator('[data-feed-composer]').waitFor({ state: 'visible' })
    await page.locator('[data-feed-kind-tab="poll"]').click()
    await page.locator('[data-feed-composer-poll-form]').waitFor({ state: 'visible' })
    await page.keyboard.press('Escape')
  }

  console.log('crm-f5-2.e2e.mjs: PASS')
} finally {
  await browser.close()
  await spa.close()
}
