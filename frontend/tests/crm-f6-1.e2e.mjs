import assert from 'node:assert/strict'
import { chromium } from 'playwright'
import { openStaticSpa } from './staticSpa.mjs'
import { responses as baseResponses } from './workspaceFixture.mjs'

const REQ_ID = '00000000-0000-4000-8000-000000000101'
const REQ_CLASSIC_ID = '00000000-0000-4000-8000-000000000102'
const CONV_ID = '00000000-0000-4000-8000-000000000201'
const CHATOM_CHANNEL_ID = '00000000-0000-4000-8000-000000000299'
const LEAD_ID = '00000000-0000-4000-8000-000000000301'
const DEAL_ID = '00000000-0000-4000-8000-000000000401'
const CONTACT_ID = '00000000-0000-4000-8000-000000000501'
const COMPANY_ID = '00000000-0000-4000-8000-000000000601'
const VIEW_OK_ID = '00000000-0000-4000-8000-000000000701'
const VIEW_FLS_ID = '00000000-0000-4000-8000-000000000702'

let canManageLeadMode = false
let leadMode = 'enabled'
let reqVersion = 2
let failConvert500Once = true
let failConvert409Once = true

const recorded = {
  leadModeChanges: [],
  claimNext: [],
  claimRow: [],
  contactDuplicates: [],
  companyDuplicates: [],
  convertRequests: [],
  requestRereads: 0,
  executedViews: [],
}

const requestsData = () => [
  {
    id: REQ_ID,
    subject: 'Внедрение CRM в отдел продаж',
    intake_channel: 'web_form',
    requester_name: 'Иван Петров',
    requester_company_name: 'ООО «Ромашка»',
    estimated_amount_minor: '15000000',
    currency: 'RUB',
    status: 'open',
    version: reqVersion,
  },
  {
    id: REQ_CLASSIC_ID,
    subject: 'Запрос на консультацию',
    intake_channel: 'email',
    requester_name: 'Мария Сидорова',
    estimated_amount_minor: '2500000',
    currency: 'RUB',
    status: 'open',
    version: 1,
  },
]

let conversationsData = [
  {
    id: CONV_ID,
    channel_type: 'telegram',
    chatom_channel_id: CHATOM_CHANNEL_ID,
    status: 'queued',
    assigned_user_id: null,
    unread_count: 3,
    version: 1,
  },
]

const leadsData = [
  {
    id: LEAD_ID,
    title: 'Потенциальный контракт с Альфой',
    estimated_amount_minor: '9000000',
    currency: 'RUB',
    status: 'open',
    version: 1,
  },
]

function assertAuthHeaders(request) {
  const headers = request.headers()
  assert.ok(headers.authorization?.startsWith('Bearer '), 'Authorization Bearer header required')
  assert.ok(headers['flexcrm-company-id'], 'FlexCrm-Company-Id header required')
  assert.ok(headers['flexcrm-active-role'], 'FlexCrm-Active-Role header required')
}

const responses = {
  ...baseResponses,
  'api/v1/ui/bootstrap': {
    ...baseResponses['api/v1/ui/bootstrap'],
    navigation: {
      default_route: '/sales',
      sidebar: [{ id: 'sales', label: 'Продажи', route: '/sales', icon: 'briefcase' }],
    },
  },
}

function attachRoutes(page) {
  return page.route('**/api/v1/**', async (route) => {
    const request = route.request()
    const url = new URL(request.url())
    const path = url.pathname

    if (path === '/api/v1/crm/requests' && request.method() === 'GET') {
      assertAuthHeaders(request)
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: requestsData(),
          meta: {
            lead_mode: leadMode,
            lead_mode_enabled: leadMode === 'enabled',
            can_manage_lead_mode: canManageLeadMode,
            open_legacy_leads_count: leadsData.length,
          },
        }),
      })
    }

    if (path === `/api/v1/crm/requests/${REQ_ID}` && request.method() === 'GET') {
      assertAuthHeaders(request)
      recorded.requestRereads++
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: requestsData().find((r) => r.id === REQ_ID),
        }),
      })
    }

    if (path === `/api/v1/crm/requests/${REQ_ID}/convert` && request.method() === 'POST') {
      assertAuthHeaders(request)
      const key = request.headers()['idempotency-key']
      const body = JSON.parse(request.postData() || '{}')
      assert.ok(key && /^[!-~]{1,128}$/.test(key), 'Idempotency-Key required on convert')
      recorded.convertRequests.push({ key, body })

      if (failConvert500Once) {
        failConvert500Once = false
        return route.fulfill({
          status: 500,
          contentType: 'application/problem+json',
          body: JSON.stringify({ title: 'Временный сбой сервера', status: 500, error_code: 'internal_error' }),
        })
      }
      if (failConvert409Once) {
        failConvert409Once = false
        reqVersion = 4
        return route.fulfill({
          status: 409,
          contentType: 'application/problem+json',
          body: JSON.stringify({ title: 'Запись устарела', status: 409, error_code: 'stale_version' }),
        })
      }
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: {
            entity_type: leadMode === 'enabled' ? 'lead' : 'deal',
            entity_id: DEAL_ID,
            source_version: reqVersion + 1,
          },
        }),
      })
    }

    if (path === '/api/v1/crm/conversations' && request.method() === 'GET') {
      assertAuthHeaders(request)
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: conversationsData,
          meta: {
            lead_mode: leadMode,
            can_manage_lead_mode: canManageLeadMode,
          },
        }),
      })
    }

    if (path === '/api/v1/crm/conversations/claim-next' && request.method() === 'POST') {
      assertAuthHeaders(request)
      const key = request.headers()['idempotency-key']
      assert.ok(key, 'Idempotency-Key required on claim-next')
      recorded.claimNext.push({ key })
      conversationsData = conversationsData.map((c) => ({
        ...c,
        status: 'assigned',
        assigned_user_id: 'u',
        version: c.version + 1,
      }))
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data: conversationsData[0] }),
      })
    }

    if (path === `/api/v1/crm/conversations/${CONV_ID}/claim` && request.method() === 'POST') {
      assertAuthHeaders(request)
      const key = request.headers()['idempotency-key']
      const body = JSON.parse(request.postData() || '{}')
      recorded.claimRow.push({ key, body })
      conversationsData = conversationsData.map((c) =>
        c.id === CONV_ID ? { ...c, status: 'assigned', assigned_user_id: 'u', version: c.version + 1 } : c,
      )
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data: conversationsData[0] }),
      })
    }

    if (path === '/api/v1/crm/leads' && request.method() === 'GET') {
      assertAuthHeaders(request)
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({ data: leadsData, meta: { lead_mode: leadMode, can_manage_lead_mode: canManageLeadMode } }),
      })
    }

    if (path === '/api/v1/crm/settings/lead-mode' && request.method() === 'PUT') {
      assertAuthHeaders(request)
      const key = request.headers()['idempotency-key']
      const body = JSON.parse(request.postData() || '{}')
      assert.ok(key, 'Idempotency-Key required on lead-mode PUT')
      recorded.leadModeChanges.push({ key, body })
      leadMode = body.mode
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: {
            enabled: leadMode === 'enabled',
            mode: leadMode,
            open_legacy_leads_count: leadsData.length,
          },
        }),
      })
    }

    if (path === '/api/v1/crm/contacts' && request.method() === 'GET') {
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [{ id: CONTACT_ID, full_name: 'Иван Петров', primary_phone: '+79991234567' }],
        }),
      })
    }

    if (path === '/api/v1/crm/companies' && request.method() === 'GET') {
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [{ id: COMPANY_ID, name: 'ООО «Ромашка»', entity_kind: 'rf_org', inn: '7707083893' }],
        }),
      })
    }

    if (path === '/api/v1/crm/contacts/duplicates' && request.method() === 'POST') {
      assertAuthHeaders(request)
      const body = JSON.parse(request.postData() || '{}')
      recorded.contactDuplicates.push(body)
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [
            {
              visibility: 'visible',
              entity_id: CONTACT_ID,
              match_score: 0.94,
              matched_signals: ['primary_phone', 'full_name'],
              owner_department_name: 'Продажи',
            },
          ],
        }),
      })
    }

    if (path === '/api/v1/crm/companies/duplicates' && request.method() === 'POST') {
      assertAuthHeaders(request)
      const body = JSON.parse(request.postData() || '{}')
      recorded.companyDuplicates.push(body)
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [
            {
              visibility: 'visible',
              entity_id: COMPANY_ID,
              match_score: 0.98,
              matched_signals: ['inn', 'name'],
              owner_department_name: 'Корпоративные продажи',
            },
            {
              visibility: 'restricted',
              match_score: 0.72,
              matched_signals: ['domain_root'],
              owner_department_name: 'VIP-отдел',
            },
          ],
        }),
      })
    }

    if (path === '/api/v1/views/saved-views' && request.method() === 'GET') {
      assertAuthHeaders(request)
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: [
            { id: VIEW_OK_ID, title: 'Горячие обращения', entityType: 'crm.request', viewType: 'list', visibility: 'private' },
            { id: VIEW_FLS_ID, title: 'Отозванное FLS-поле', entityType: 'crm.request', viewType: 'list', visibility: 'private' },
          ],
        }),
      })
    }

    if (path === `/api/v1/views/saved-views/${VIEW_OK_ID}/execute` && request.method() === 'POST') {
      assertAuthHeaders(request)
      recorded.executedViews.push(VIEW_OK_ID)
      return route.fulfill({
        status: 200,
        contentType: 'application/json',
        body: JSON.stringify({
          data: {
            viewId: VIEW_OK_ID,
            entityType: 'crm.request',
            viewType: 'list',
            rows: [requestsData()[0]],
            _fls_masked_fields: ['estimated_amount_minor'],
            nextCursor: null,
          },
        }),
      })
    }

    if (path === `/api/v1/views/saved-views/${VIEW_FLS_ID}/execute` && request.method() === 'POST') {
      assertAuthHeaders(request)
      recorded.executedViews.push(VIEW_FLS_ID)
      return route.fulfill({
        status: 403,
        contentType: 'application/problem+json',
        body: JSON.stringify({
          title: 'Поле представления запрещено политикой FLS',
          status: 403,
          error_code: 'fls_field_denied',
        }),
      })
    }

    return route.continue()
  })
}

const browser = await chromium.launch()
try {
  const { page, errors } = await openStaticSpa(browser, responses)
  await attachRoutes(page)
  await page.setViewportSize({ width: 1440, height: 900 })

  // 1. Load /sales without manage lead-mode permission -> toggle MUST be hidden
  await page.goto('/sales')
  await page.locator('[data-sales-screen]').waitFor()
  await page.locator(`[data-request-row="${REQ_ID}"]`).waitFor()
  assert.equal(await page.locator('[data-lead-mode-panel]').count(), 0, 'lead-mode panel must be hidden without can_manage_lead_mode')

  // 2. Conversations tab -> Messenger link + claim-next + claim row
  await page.locator('[data-sales-tab="conversations"]').click()
  await page.locator(`[data-conversation-row="${CONV_ID}"]`).waitFor()
  const messengerHref = await page.locator(`[data-messenger-link="${CONV_ID}"]`).getAttribute('href')
  assert.equal(messengerHref, `/messenger/${CHATOM_CHANNEL_ID}`)
  const [claimNextRes] = await Promise.all([
    page.waitForResponse((res) => res.url().includes('/api/v1/crm/conversations/claim-next') && res.status() === 200),
    page.locator('[data-claim-next]').click(),
  ])
  assert.ok(claimNextRes.ok())
  await page.locator('[data-sales-notice]').waitFor()
  assert.equal(recorded.claimNext.length, 1, 'Expected claim-next POST')
  const [claimRowRes] = await Promise.all([
    page.waitForResponse((res) => res.url().includes(`/api/v1/crm/conversations/${CONV_ID}/claim`) && res.status() === 200),
    page.locator(`[data-claim-conversation="${CONV_ID}"]`).click(),
  ])
  assert.ok(claimRowRes.ok())
  assert.equal(recorded.claimRow.length, 1, 'Expected direct claim POST')

  // 3. Enable can_manage_lead_mode, reload -> switch to graceful_drain
  canManageLeadMode = true
  await page.goto('/sales?tab=requests')
  await page.locator('[data-lead-mode-panel]').waitFor()
  await page.locator('[data-lead-mode-option="graceful_drain"]').click()
  await page.waitForFunction(() => document.querySelector('[data-lead-mode-badge]')?.textContent?.includes('graceful_drain'))
  assert.equal(recorded.leadModeChanges.length, 1)
  assert.equal(recorded.leadModeChanges[0].body.mode, 'graceful_drain')

  // 4. Open QualificationSheet (direct path request -> deal)
  const trigger = page.locator(`[data-qualify-request="${REQ_ID}"]`)
  await trigger.focus()
  await trigger.click()
  const sheet = page.locator('[data-qualification-sheet][data-qualification-path="direct"]')
  await sheet.waitFor()
  assert.ok(await page.locator('[data-counterparty-separation-note]').isVisible(), 'Counterparty separation note must be visible')

  // Company duplicate check with matched_signals & match_score
  await page.locator('[data-company-mode="new"]').click()
  await page.locator('[data-company-inn] input').first().fill('7707083893')
  await page.locator('[data-duplicate-check-company]').click()
  const companyDupList = page.locator('[data-duplicate-list-company]')
  await companyDupList.waitFor()
  assert.equal(await companyDupList.locator('[data-duplicate-item]').count(), 2)
  assert.equal(await companyDupList.locator(`[data-use-company-duplicate="${COMPANY_ID}"]`).count(), 1)
  assert.equal(await companyDupList.locator('[data-duplicate-visibility="restricted"] button').count(), 0, 'Restricted duplicate must not expose select button')
  await companyDupList.locator(`[data-use-company-duplicate="${COMPANY_ID}"]`).click()

  // Contact duplicate check
  await page.locator('[data-contact-mode="new"]').click()
  await page.locator('[data-contact-phone] input').first().fill('+79991234567')
  await page.locator('[data-duplicate-check-contact]').click()
  const contactDupList = page.locator('[data-duplicate-list-contact]')
  await contactDupList.waitFor()
  assert.equal(await contactDupList.locator('[data-duplicate-score]').count(), 1)
  await contactDupList.locator(`[data-use-contact-duplicate="${CONTACT_ID}"]`).click()

  // 500 -> Retry holds exact same Idempotency-Key
  await page.locator('[data-qualification-submit]').click()
  await page.locator('[data-qualification-error]').waitFor()
  await page.locator('[data-qualification-retry]').click()
  // Second call returns 409 -> re-reads request v4 & shows conflict banner
  await page.locator('[data-qualification-conflict]').waitFor()
  assert.equal(recorded.convertRequests.length, 2)
  assert.equal(
    recorded.convertRequests[0].key,
    recorded.convertRequests[1].key,
    'Retry must hold identical Idempotency-Key',
  )
  assert.ok(recorded.requestRereads >= 1, '409 must trigger re-read of source record')
  await page.waitForFunction(() => document.querySelector('[data-qualification-version]')?.textContent?.includes('v4'))

  // Third submit succeeds with new key & refreshed version 4
  await page.locator('[data-qualification-submit]').click()
  await page.locator('[data-qualification-success][data-converted-entity-type="deal"]').waitFor()
  assert.equal(recorded.convertRequests.length, 3)
  assert.notEqual(
    recorded.convertRequests[2].key,
    recorded.convertRequests[1].key,
    'Post-409 submit must use a fresh Idempotency-Key',
  )
  assert.equal(recorded.convertRequests[2].body.version, 4)

  // Close with Escape and verify focus returns to trigger
  await page.keyboard.press('Escape')
  await sheet.waitFor({ state: 'hidden' })
  await page.waitForFunction((id) => document.activeElement?.getAttribute('data-qualify-request') === id, REQ_ID)

  // 5. SavedViews F5 reload persistence
  await page.goto(`/sales?tab=requests&viewId=${VIEW_OK_ID}`)
  await page.locator('[data-fls-masked-notice]').waitFor()
  assert.ok(recorded.executedViews.includes(VIEW_OK_ID), 'F5 reload must execute viewId from URL')

  // 6. SavedViews 403 revoked FLS field renders safe FxAlert
  await page.goto(`/sales?tab=requests&viewId=${VIEW_FLS_ID}`)
  await page.locator('[data-saved-view-fls-alert]').waitFor()
  assert.equal(await page.locator('[data-requests-table]').count(), 0, 'Rows must be hidden on FLS 403 error')

  assert.deepEqual(errors, [], `Page errors: ${errors.join('; ')}`)
  console.log('F6.1 sales qualification e2e passed')
} finally {
  await browser.close()
}
