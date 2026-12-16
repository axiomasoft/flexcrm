import { existsSync } from 'node:fs'

// Serve the same generated HTML as nginx, with optional local API fixtures.
export async function openStaticSpa(browser, responses = {}) {
  const origin = 'http://localhost'
  const page = await browser.newPage({ baseURL: origin, serviceWorkers: 'block' })
  page.setDefaultTimeout(7500)
  const errors = []
  const scripts = new Set()
  page.on('pageerror', (error) => errors.push(error.message))
  await page.route('**/*', async (route) => {
    const url = new URL(route.request().url())
    if (url.origin !== origin) return route.abort()
    const file = url.pathname.slice(1)
    if (file === 'sanctum/csrf-cookie') return route.fulfill({ status: 204 })
    if (Object.hasOwn(responses, file)) {
      const fixture = responses[file]
      return route.fulfill({
        json: typeof fixture === 'function' ? fixture(route.request()) : fixture,
      })
    }
    if (file.startsWith('api/')) {
      errors.push('Unexpected request: ' + file)
      return route.fulfill({ status: 404 })
    }
    const root = '.output/public/'
    if (file.startsWith('_nuxt/') || file === 'runtime-config.json') {
      if (file.endsWith('.js')) scripts.add(file)
      return route.fulfill({ path: root + file })
    }
    const html = root + file + '/index.html'
    return route.fulfill({ path: existsSync(html) ? html : root + '200.html' })
  })
  return { page, errors, scripts }
}
