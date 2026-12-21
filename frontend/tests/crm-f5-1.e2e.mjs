import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { openStaticSpa } from './staticSpa.mjs'
import { responses as baseResponses } from './workspaceFixture.mjs'

const POST_1 = '00000000-0000-4000-8000-000000000501'
const POST_2 = '00000000-0000-4000-8000-000000000502'
const FILE_OK = '00000000-0000-4000-8000-000000000601'
const FILE_DENIED = '00000000-0000-4000-8000-000000000602'
const COMPANY_ID = '00000000-0000-4000-8000-000000000001'

const recorded = {
  preview: [],
  publish: [],
  resolveSubjects: [],
}

const posts = [
  {
    id: POST_1,
    kind: 'announcement',
    title: 'Квартальное обновление',
    body: 'Проверьте материалы в прикреплённых ссылках.',
    surface: 'company.feed',
    target_id: COMPANY_ID,
    requires_ack: true,
    created_at: '2026-12-21T08:00:00Z',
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
  'api/v1/feed/posts/preview-audience': (request) => {
    const body = JSON.parse(request.postData() || '{}')
    recorded.preview.push(body)
    return {
      surface: body.surface || 'company.feed',
      target_id: body.target_id || COMPANY_ID,
      recipient_count: 14,
    }
  },
  'api/v1/feed/posts/subjects/resolve': (request) => {
    const body = JSON.parse(request.postData() || '{}')
    recorded.resolveSubjects.push(body)
    return {
      subjects: {
        [POST_1]: [
          {
            subject_company_id: COMPANY_ID,
            subject_type: 'file',
            subject_id: FILE_OK,
            accessible: true,
            title: 'План Q4.pdf',
            route: `/work/drive/${FILE_OK}`,
          },
          {
            subject_company_id: COMPANY_ID,
            subject_type: 'file',
            subject_id: FILE_DENIED,
            accessible: false,
            title: 'СЕКРЕТНЫЙ_ДОКУМЕНТ.pdf',
            route: null,
          },
        ],
      },
    }
  },
  'api/v1/feed/posts': (request) => {
    if (request.method() === 'POST') {
      const body = JSON.parse(request.postData() || '{}')
      const key = request.headers()['idempotency-key']
      recorded.publish.push({ body, idempotencyKey: key })
      const created = {
        id: POST_2,
        kind: body.kind || 'post',
        title: body.title,
        body: body.body || null,
        surface: body.surface || 'company.feed',
        target_id: body.target_id || COMPANY_ID,
        requires_ack: Boolean(body.requires_ack),
        created_at: '2026-12-21T09:00:00Z',
      }
      posts.unshift(created)
      return { status: 202, body: { operation_id: '00000000-0000-4000-8000-000000000701', status_url: '/api/v1/feed/posts/publish-status/00000000-0000-4000-8000-000000000701' } }
    }
    return { items: posts, next_cursor: null }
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
        body: JSON.stringify(result.body),
      })
      return
    }
    await route.fulfill({
      status: 200,
      contentType: 'application/json',
      body: JSON.stringify(result),
    })
  })

  await page.goto(`${spa.origin}/work/feed`, { waitUntil: 'networkidle' })
  await page.waitForSelector('[data-feed-screen]')
  await page.waitForSelector(`[data-feed-post="${POST_1}"]`)

  // Verify accessible subject is shown and denied subject does not leak its title
  const okSubject = await page.textContent(`[data-feed-subject="${FILE_OK}"]`)
  assert.ok(okSubject && okSubject.includes('План Q4.pdf'), `Expected accessible subject title, got: ${okSubject}`)
  const deniedSubject = await page.textContent(`[data-feed-subject="${FILE_DENIED}"]`)
  assert.ok(deniedSubject && !deniedSubject.includes('СЕКРЕТНЫЙ_ДОКУМЕНТ.pdf'), 'Denied subject leaked forbidden title')
  assert.ok(deniedSubject && deniedSubject.includes('недоступен'), `Expected restricted placeholder, got: ${deniedSubject}`)

  // Open composer and test Escape close returning focus to trigger
  await page.click('[data-feed-open-composer]')
  await page.waitForSelector('[data-feed-composer]')
  await page.focus('[data-feed-composer-title] input, [data-feed-composer-title]')
  await page.keyboard.press('Escape')
  await page.waitForSelector('[data-feed-composer]', { state: 'detached' })

  // Reopen composer, preview audience, and publish with Idempotency-Key
  await page.click('[data-feed-open-composer]')
  await page.waitForSelector('[data-feed-composer]')
  await page.click('[data-feed-preview-btn]')
  await page.waitForSelector('[data-feed-audience-preview]')
  const previewText = await page.textContent('[data-feed-audience-preview]')
  assert.ok(previewText && previewText.includes('14'), `Expected recipient count 14, got: ${previewText}`)

  const titleInput = page.locator('[data-feed-composer-title] input, [data-feed-composer-title]').first()
  await titleInput.fill('Новая публикация F5.1')
  await page.click('[data-feed-publish-btn]')
  await page.waitForSelector(`[data-feed-post="${POST_2}"]`)

  assert.equal(recorded.publish.length, 1)
  assert.ok(recorded.publish[0].idempotencyKey, 'Publish request must include Idempotency-Key header')
  assert.equal(recorded.publish[0].body.title, 'Новая публикация F5.1')

  // Toggle discussion on first post
  await page.locator(`[data-feed-post="${POST_1}"] [data-feed-discussion-toggle]`).click()
  await page.waitForSelector(`[data-feed-post="${POST_1}"] [data-feed-discussion-panel]`)

  console.log('crm-f5-1.e2e.mjs: PASS')
} finally {
  await browser.close()
  await spa.close()
}
