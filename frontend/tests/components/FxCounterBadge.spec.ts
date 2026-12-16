import { createVaporApp } from 'vue'
import { describe, expect, it } from 'vitest'
import FxCounterBadge from '~/components/ui/FxCounterBadge.vue'

function mountVapor(props: Record<string, unknown>) {
  const container = document.createElement('div')
  document.body.appendChild(container)
  const app = createVaporApp(FxCounterBadge, props)
  app.mount(container)
  return {
    container,
    unmount: () => {
      app.unmount()
      container.remove()
    },
  }
}

describe('FxCounterBadge (Vapor leaf component)', () => {
  it('renders count with accessible Russian aria-label and tone modifier', () => {
    const mounted = mountVapor({ count: 5, tone: 'alert' })
    try {
      const el = mounted.container.querySelector('.fx-counter')
      expect(el).not.toBeNull()
      expect(el?.textContent?.trim()).toBe('5')
      expect(el?.classList.contains('--alert')).toBe(true)
      expect(el?.getAttribute('aria-label')).toBe('5 непрочитанных')
    } finally {
      mounted.unmount()
    }
  })

  it('caps large numbers at max+ and hides when count is 0', () => {
    const capped = mountVapor({ count: 142, max: 99 })
    try {
      const el = capped.container.querySelector('.fx-counter')
      expect(el?.textContent?.trim()).toBe('99+')
    } finally {
      capped.unmount()
    }

    const zero = mountVapor({ count: 0 })
    try {
      expect(zero.container.querySelector('.fx-counter')).toBeNull()
    } finally {
      zero.unmount()
    }
  })
})
