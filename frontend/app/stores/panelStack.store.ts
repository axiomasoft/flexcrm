import { defineStore } from 'pinia'
import { computed, nextTick, onScopeDispose, shallowRef, watch } from 'vue'
import { useRouter } from 'vue-router'
import { normalizeSectionPath, SECTION_ROUTE_ALIASES } from '~/core/navigation/navTree'
import { useSessionStore } from './session.store'
import {
  canAppendPanel,
  panelKey,
  panelQuery,
  readPanels,
  type PanelDescriptor,
} from '~/core/contracts/panel'

type FocusAnchor = { trigger: string } | { selector: string }
type ScrollPosition = { top: number; left: number }
type PanelEntry = {
  parent: string
  scope: string
  anchors: Record<string, FocusAnchor>
  scrolls?: Record<string, ScrollPosition>
}

function focusRoot(index: number) {
  return document.querySelector<HTMLElement>(index > 0
    ? `[data-workspace-panel="${index - 1}"]`
    : '[data-workspace-list]')
}

function scrollContainer(root: HTMLElement | null, index: number) {
  if (!root) return null
  if (index > 0) return root.querySelector<HTMLElement>('.n-card__content') ?? root
  const workspace = root.closest<HTMLElement>('.fx-shell__workspace')
  if (workspace) return workspace
  return root.scrollHeight > root.clientHeight || root.scrollWidth > root.clientWidth ? root : null
}

function focusSelector(root: HTMLElement, element: HTMLElement) {
  const steps: string[] = []
  for (let node: Element | null = element; node && node !== root; node = node.parentElement) {
    const siblings = Array.from(node.parentElement?.children ?? []).filter((el) => el.tagName === node?.tagName)
    steps.unshift(`${node.localName}:nth-of-type(${siblings.indexOf(node) + 1})`)
  }
  return steps.join(' > ')
}

function anchorsPanel(marker: string, panel: PanelDescriptor) {
  const key = panelKey(panel)
  return marker === key || (panel.kind === 'project' && [key + ':title', key + ':members'].includes(marker))
}

export const usePanelStackStore = defineStore('panelStack', () => {
  const router = useRouter()
  const session = useSessionStore()
  const dismissed = shallowRef<typeof router.currentRoute.value>()
  const refused = shallowRef<{ route: typeof router.currentRoute.value; count: number }>()
  const denied = shallowRef<ReadonlySet<string>>(new Set())
  const stack = computed(() => {
    const route = router.currentRoute.value
    if (route === dismissed.value) return []
    const requested = readPanels(route)
    return refused.value?.route === route ? requested.slice(0, refused.value.count) : requested
  })
  const scope = computed(() => JSON.stringify(session.queryScope.slice(0, -1)))
  const guards = new Map<string, () => boolean>()
  const triggers = new Map<string, HTMLElement>()
  let anchors: Record<string, FocusAnchor> = {}
  let scrolls: Record<string, ScrollPosition> = {}
  let stopFocusWait: (() => void) | undefined

  function entry(): PanelEntry | undefined {
    const value = router.options.history.state.workspacePanels as PanelEntry | undefined
    return value?.scope === scope.value ? value : undefined
  }

  // A deep link has no history entries for its parents. Build them without
  // navigating through intermediate routes or mounting their panels.
  function seedPanelHistory(route: typeof router.currentRoute.value) {
    const requested = readPanels(route)
    if (requested.length < 2 || entry()) return
    if (Object.hasOwn(SECTION_ROUTE_ALIASES, normalizeSectionPath(route.path))) return

    const history = router.options.history
    const pathFor = (depth: number) => router.resolve({
      path: route.path,
      query: panelQuery(route, requested.slice(0, depth)),
      hash: route.hash,
    }).fullPath
    let parent = pathFor(0)
    history.replace(parent, { workspacePanels: null })
    for (let depth = 1; depth <= requested.length; depth++) {
      const path = depth === requested.length ? route.fullPath : pathFor(depth)
      history.push(path, { workspacePanels: { parent, scope: scope.value, anchors: {} } })
      parent = path
    }
  }

  watch(router.currentRoute, (route, previous) => {
    stopFocusWait?.()
    if (!previous || previous.path !== route.path || !readPanels(previous).length) {
      seedPanelHistory(route)
    }
    Object.assign(anchors, entry()?.anchors)
    Object.assign(scrolls, entry()?.scrolls)
  }, { flush: 'sync', immediate: true })

  // The account/company transition itself may run inside a route guard. Do not start
  // a second navigation from it or reuse the previous route while the new one resolves.
  watch(
    () => session.queryScope,
    () => {
      guards.clear()
      triggers.clear()
      anchors = {}
      scrolls = {}
      denied.value = new Set()
      stopFocusWait?.()
      dismissed.value = router.currentRoute.value
    },
    { flush: 'sync' },
  )

  function beforeClose(panel: PanelDescriptor, guard: () => boolean) {
    const key = panelKey(panel)
    guards.set(key, guard)
    return () => {
      if (guards.get(key) === guard) guards.delete(key)
    }
  }

  // Check Back, Forward and direct navigation through the same path as the close button.
  const unregister = router.beforeEach((to, from) => {
    const next = readPanels(to)
    const previous = readPanels(from)
    let common = 0
    while (
      to.path === from.path &&
      common < Math.min(next.length, previous.length) &&
      panelKey(next[common]!) === panelKey(previous[common]!)
    )
      common++
    return previous
      .slice(common)
      .reverse()
      .every((panel) => guards.get(panelKey(panel))?.() ?? true)
  })
  onScopeDispose(unregister)
  onScopeDispose(() => stopFocusWait?.())

  function anchorKey(index: number, panel: PanelDescriptor) {
    return JSON.stringify([router.currentRoute.value.path, index, panelKey(panel)])
  }

  function open(panel: PanelDescriptor, trigger?: HTMLElement) {
    if (!canAppendPanel(stack.value, panel)) return
    const route = router.currentRoute.value
    const index = stack.value.length
    const next = [...stack.value, panel]
    const nextAnchors: Record<string, FocusAnchor> = {}
    const nextScrolls: Record<string, ScrollPosition> = {}
    if (typeof document !== 'undefined') {
      const root = focusRoot(index)
      const key = anchorKey(index, panel)
      const scroller = scrollContainer(root, index)
      if (scroller) {
        scrolls[key] = { top: scroller.scrollTop, left: scroller.scrollLeft }
      }
      const source = trigger ?? document.activeElement
      if (root && source instanceof HTMLElement && source !== root && root.contains(source)) {
        const marker = source.dataset.panelTrigger
        if (marker && anchorsPanel(marker, panel)) {
          triggers.set(key, source)
          anchors[key] = { trigger: marker }
        } else if (index > 0 || !/^\/work\/(tasks|projects)\/?$/.test(route.path)) {
          triggers.set(key, source)
          if (index > 0) anchors[key] = { selector: focusSelector(root, source) }
        }
      }
      next.forEach((item, layer) => {
        const itemKey = anchorKey(layer, item)
        const anchor = anchors[itemKey]
        if (anchor) nextAnchors[itemKey] = anchor
        const scroll = scrolls[itemKey]
        if (scroll) nextScrolls[itemKey] = scroll
      })
    }
    return router.push({
      query: panelQuery(route, next),
      hash: route.hash,
      state: { workspacePanels: { parent: route.fullPath, scope: scope.value, anchors: nextAnchors, scrolls: nextScrolls } },
    })
  }

  function requestClose() {
    if (!stack.value.length) return
    const route = router.currentRoute.value
    const destination = { query: panelQuery(route, stack.value.slice(0, -1)), hash: route.hash }
    if (entry()?.parent !== router.resolve(destination).fullPath)
      return router.replace({ ...destination, state: { workspacePanels: null } })
    return new Promise<void>((resolve) => {
      const stop = router.afterEach(() => {
        stop()
        resolve()
      })
      router.back()
    })
  }

  function restoreScroll(root: HTMLElement, index: number, saved?: ScrollPosition) {
    if (!saved) return
    const scroller = scrollContainer(root, index)
    if (!scroller) return
    scroller.scrollTop = saved.top
    scroller.scrollLeft = saved.left
  }

  function restoreFocus(panel: PanelDescriptor, index: number) {
    if (stack.value.length !== index) return
    const root = focusRoot(index)
    if (!root) return
    const key = anchorKey(index, panel)
    const trigger = triggers.get(key)
    const anchor = anchors[key] && typeof anchors[key] === 'object' ? anchors[key] : undefined
    const savedScroll = scrolls[key]
    const marker = anchor && 'trigger' in anchor && anchorsPanel(anchor.trigger, panel)
      ? anchor.trigger
      : panelKey(panel)
    const selector = index > 0 && anchor && 'selector' in anchor ? anchor.selector : undefined
    triggers.delete(key)
    delete anchors[key]
    delete scrolls[key]
    stopFocusWait?.()
    const findTrigger = () => {
      if (trigger && root.contains(trigger) &&
        (!trigger.dataset.panelTrigger || anchorsPanel(trigger.dataset.panelTrigger, panel))) return trigger
      const explicit = root.querySelector<HTMLElement>(`[data-panel-trigger="${CSS.escape(marker)}"]`)
      if (explicit || index === 0 || panel.kind === 'document') return explicit
      // List anchors always identify a specific record. A nested sheet can have a structural selector.
      if (selector && /^[a-z][a-z0-9-]*:nth-of-type\(\d+\)( > [a-z][a-z0-9-]*:nth-of-type\(\d+\))*$/.test(selector))
        return root.querySelector<HTMLElement>(`:scope > ${selector}`)
    }
    const target = findTrigger()
    if (target) {
      if (savedScroll) {
        target.focus({ preventScroll: true })
        restoreScroll(root, index, savedScroll)
      } else {
        target.focus()
      }
      return
    }
    if (savedScroll) {
      root.focus({ preventScroll: true })
      restoreScroll(root, index, savedScroll)
    } else {
      root.focus()
    }
    if (!anchor && panel.kind === 'project') return
    // A reloaded parent can finish loading the initiating row after the sheet leaves.
    const observer = new MutationObserver(() => {
      if (document.activeElement !== root) return stopFocusWait?.()
      const available = findTrigger()
      if (available) {
        if (savedScroll) {
          available.focus({ preventScroll: true })
          restoreScroll(root, index, savedScroll)
        } else {
          available.focus()
        }
        stopFocusWait?.()
      }
    })
    const timer = window.setTimeout(() => stopFocusWait?.(), 3000)
    stopFocusWait = () => {
      observer.disconnect()
      window.clearTimeout(timer)
      stopFocusWait = undefined
    }
    observer.observe(root, { subtree: true, childList: true })
  }

  function allow(panel: PanelDescriptor) {
    const key = panelKey(panel)
    if (!denied.value.has(key)) return
    const next = new Set(denied.value)
    next.delete(key)
    denied.value = next
  }

  async function rejectFrom(count: number, unauthorized = true) {
    const route = router.currentRoute.value
    const requested = stack.value
    const panel = requested[count]
    if (!panel) return
    if (unauthorized) denied.value = new Set([...denied.value, panelKey(panel)])
    requested.slice(count).forEach((panel) => guards.delete(panelKey(panel)))
    refused.value = { route, count }
    await nextTick()
    if (route !== router.currentRoute.value || dismissed.value === route) return
    return router.replace({
      query: panelQuery(route, requested.slice(0, count)),
      hash: route.hash,
      state: { workspacePanels: null },
    })
  }

  function resetForce() {
    guards.clear()
    scrolls = {}
    refused.value = undefined
    const route = router.currentRoute.value
    if (readPanels(route).length)
      return router.replace({ query: panelQuery(route, []), hash: route.hash })
  }

  return { stack, denied, open, beforeClose, requestClose, restoreFocus, allow, rejectFrom, resetForce }
})
