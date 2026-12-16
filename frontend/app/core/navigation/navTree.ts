import type { SidebarEntry, TopNavItem, WorkspaceRailTab } from '~/core/contracts/shell.contracts'

export interface ActiveNavMatch {
  readonly section: SidebarEntry
  readonly topItem: TopNavItem | null
  readonly shortcuts?: TopNavItem[]
  readonly railTab: WorkspaceRailTab | null
  readonly ancestorGroupIds: readonly string[]
}

export interface OverflowSplit {
  readonly visible: readonly TopNavItem[]
  readonly overflow: readonly TopNavItem[]
}

function normalizePath(path: string): string {
  const clean = path.split('?')[0]?.split('#')[0] ?? '/'
  return clean.length > 1 ? clean.replace(/\/+$/, '') : clean
}

function pathScore(candidate: string | undefined, target: string): number {
  if (!candidate) return 0
  const normCandidate = normalizePath(candidate)
  if (normCandidate === target) return normCandidate.length + 1000
  if (target.startsWith(`${normCandidate}/`)) return normCandidate.length
  return 0
}

export function flattenSidebarItems(entries: readonly SidebarEntry[]): SidebarEntry[] {
  const result: SidebarEntry[] = []
  for (const entry of entries) {
    if (entry.type === 'item') {
      result.push(entry)
    }
    if (entry.children?.length) {
      result.push(...flattenSidebarItems(entry.children))
    }
  }
  return result
}

export function getGroupUnreadTotal(entry: SidebarEntry): number {
  let total = entry.badge_count ?? 0
  if (entry.children?.length) {
    for (const child of entry.children) {
      total += getGroupUnreadTotal(child)
    }
  }
  return total
}

export function collectDefaultExpandedGroupIds(entries: readonly SidebarEntry[]): string[] {
  const ids: string[] = []
  for (const entry of entries) {
    if (entry.type === 'group') {
      if (entry.default_expanded) ids.push(entry.id)
      if (entry.children?.length) {
        ids.push(...collectDefaultExpandedGroupIds(entry.children))
      }
    }
  }
  return ids
}

interface BestCandidate {
  score: number
  section: SidebarEntry
  topItem: TopNavItem | null
  shortcuts?: TopNavItem[]
  railTab: WorkspaceRailTab | null
  ancestors: string[]
}

export function findActiveNavMatch(
  entries: readonly SidebarEntry[],
  currentPath: string,
): ActiveNavMatch | null {
  const target = normalizePath(currentPath)
  const state: { best: BestCandidate | null } = { best: null }

  function walk(list: readonly SidebarEntry[], ancestors: string[]): void {
    for (const entry of list) {
      if (entry.type === 'group') {
        if (entry.children?.length) {
          walk(entry.children, [...ancestors, entry.id])
        }
        continue
      }

      let sectionScore = pathScore(entry.route, target)
      let matchedTop: TopNavItem | null = null
      let matchedRail: WorkspaceRailTab | null = null

      if (entry.top_menu?.length) {
        for (const top of entry.top_menu) {
          let s = pathScore(top.route, target)
          if (top.children?.length) {
            for (const sub of top.children) {
              const subScore = pathScore(sub.route, target)
              if (subScore > s) s = subScore
            }
          }
          if (s > sectionScore) {
            sectionScore = s
            matchedTop = top
          } else if (s > 0 && !matchedTop) {
            matchedTop = top
          }
        }
      }

      if (entry.workspace_rail?.tabs?.length) {
        for (const tab of entry.workspace_rail.tabs) {
          const rScore = pathScore(tab.route, target)
          if (rScore > 0) {
            matchedRail = tab
            if (rScore > sectionScore) sectionScore = rScore
          }
        }
      }

      if (sectionScore > 0 && (!state.best || sectionScore > state.best.score)) {
        state.best = {
          score: sectionScore,
          section: entry,
          topItem: entry.pinned
            ? { id: entry.id, title: entry.title, route: entry.route! }
            : (matchedTop ?? entry.top_menu?.[0] ?? null),
          shortcuts: entry.pinned
            ? list
                .filter((s) => s.pinned && s.route)
                .map((s) => ({ id: s.id, title: s.title, route: s.route! }))
            : undefined,
          railTab: matchedRail,
          ancestors,
        }
      }
    }
  }

  walk(entries, [])
  if (!state.best) return null

  return {
    section: state.best.section,
    topItem: state.best.topItem,
    shortcuts: state.best.shortcuts,
    railTab: state.best.railTab,
    ancestorGroupIds: state.best.ancestors,
  }
}

/**
 * Splits contextual top-menu items into visible tabs & «Ещё» overflow sorted by priority,
 * keeping the currently active item visible even if its priority was lower (`00b-obolochka.md`).
 */
export function splitOverflowItems(
  items: readonly TopNavItem[],
  maxVisible: number,
  activeItemId: string | null,
): OverflowSplit {
  if (items.length <= maxVisible || maxVisible <= 0) {
    return { visible: [...items], overflow: [] }
  }

  const ordered = [...items].sort((a, b) => (b.priority ?? 50) - (a.priority ?? 50))
  const visible = ordered.slice(0, maxVisible)
  const overflow = ordered.slice(maxVisible)

  if (activeItemId && overflow.some((i) => i.id === activeItemId)) {
    const activeIdx = overflow.findIndex((i) => i.id === activeItemId)
    const [activeItem] = overflow.splice(activeIdx, 1)
    const swapped = visible.pop()
    if (activeItem) visible.push(activeItem)
    if (swapped) overflow.unshift(swapped)
  }

  // Restore original backend order for visible tabs so priority only controls who stays in bar
  const orderMap = new Map(items.map((item, idx) => [item.id, idx]))
  visible.sort((a, b) => (orderMap.get(a.id) ?? 0) - (orderMap.get(b.id) ?? 0))

  return { visible, overflow }
}

export function buildSectionBreadcrumbs(match: ActiveNavMatch | null): string[] {
  if (!match) return ['FlexCRM']
  const crumbs = [match.section.title]
  if (match.topItem && match.topItem.title !== match.section.title) {
    crumbs.push(match.topItem.title)
  }
  if (
    match.railTab &&
    match.railTab.title !== match.topItem?.title &&
    match.railTab.title !== match.section.title
  ) {
    crumbs.push(match.railTab.title)
  }
  return crumbs
}
