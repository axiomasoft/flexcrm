export type MarginAnchorInput = {
  id: string
  from: number
  top: number
  createdAt: string
  height?: number
}

export type MarginSlot =
  | {
      kind: 'thread'
      key: string
      top: number
      threadId: string
      groupIds?: string[]
      indexInGroup?: number
      totalInGroup?: number
    }
  | {
      kind: 'group'
      key: string
      top: number
      threadIds: string[]
      label: string
    }

export type LayoutOptions = {
  activeId?: string
  draftTop?: number
  draftHeight?: number
  cardGap?: number
  maxShift?: number
  lineClusterThreshold?: number
  estimatedCardHeight?: number
}

export const CARD_GAP = 12
export const MAX_SHIFT = 48
export const LINE_CLUSTER_THRESHOLD = 20
export const ESTIMATED_CARD_HEIGHT = 104

export function pluralRu(count: number, one: string, few: string, many: string): string {
  const abs = Math.abs(count) % 100
  const mod10 = abs % 10
  if (abs >= 11 && abs <= 19) return `${count} ${many}`
  if (mod10 === 1) return `${count} ${one}`
  if (mod10 >= 2 && mod10 <= 4) return `${count} ${few}`
  return `${count} ${many}`
}

export function formatDiscussionsLabel(count: number): string {
  return pluralRu(count, 'обсуждение', 'обсуждения', 'обсуждений')
}

export function formatRepliesLabel(count: number): string {
  return pluralRu(count, 'ответ', 'ответа', 'ответов')
}

export function formatGroupCounter(indexZeroBased: number, total: number): string {
  return `${Math.max(1, indexZeroBased + 1)} из ${Math.max(1, total)}`
}

export function findMatchingRanges<T extends { commentId: string; from: number; to: number; resolved?: boolean }>(
  ranges: readonly T[],
  pos: number,
  includeResolvedId?: string,
): T[] {
  return ranges.filter((range) => {
    if (range.resolved && range.commentId !== includeResolvedId) return false
    return range.from <= pos && pos < range.to
  })
}

function compareAnchors(a: MarginAnchorInput, b: MarginAnchorInput): number {
  if (a.top !== b.top) return a.top - b.top
  if (a.from !== b.from) return a.from - b.from
  if (a.createdAt !== b.createdAt) return a.createdAt.localeCompare(b.createdAt)
  return a.id.localeCompare(b.id)
}

type Cluster = {
  items: MarginAnchorInput[]
  anchorTop: number
  height: number
  hasPriority: boolean
}

/**
 * Deterministic margin layout for open root comment threads (UI-70 §4):
 * - Distant threads stay at their first-line anchor `top`.
 * - Slightly overlapping neighbors shift within `maxShift` with `cardGap`.
 * - Dense clusters on the same visual line (e.g., 10 threads on one line) collapse
 *   into a single group marker instead of cascading hundreds of pixels down.
 * - If one thread in a cluster is active, that card stays pinned at the anchor line
 *   with group navigation metadata (`indexInGroup`, `totalInGroup`, `groupIds`).
 * - Order never changes based on last reply time.
 */
export function layoutMarginComments(
  items: readonly MarginAnchorInput[],
  options: LayoutOptions = {},
): MarginSlot[] {
  const cardGap = options.cardGap ?? CARD_GAP
  const maxShift = options.maxShift ?? MAX_SHIFT
  const lineThreshold = options.lineClusterThreshold ?? LINE_CLUSTER_THRESHOLD
  const defaultHeight = options.estimatedCardHeight ?? ESTIMATED_CARD_HEIGHT
  const activeId = options.activeId

  if (!items.length) return []

  const sorted = [...items].sort(compareAnchors)
  const clusters: Cluster[] = []

  for (const item of sorted) {
    const last = clusters[clusters.length - 1]
    const h = item.height ?? defaultHeight
    if (last && Math.abs(item.top - last.items[0]!.top) <= lineThreshold) {
      last.items.push(item)
      if (item.id === activeId) {
        last.hasPriority = true
        last.height = h
        last.anchorTop = item.top
      }
    } else {
      clusters.push({
        items: [item],
        anchorTop: item.top,
        height: h,
        hasPriority: item.id === activeId,
      })
    }
  }

  const markerHeight = 40
  const placed: Array<Cluster & { top: number; collapsed: boolean }> = []
  const draft = options.draftTop
  const belowDraft = (draft ?? 0) + (options.draftHeight ?? defaultHeight) + cardGap
  function clearDraft(top: number, height: number) {
    return draft !== undefined && top < belowDraft && top + height + cardGap > draft
      ? belowDraft
      : top
  }

  for (const cluster of clusters) {
    const collapsed = cluster.items.length > 1 && !cluster.hasPriority
    const height = collapsed ? markerHeight : cluster.height
    const anchor = Math.max(0, cluster.anchorTop)
    if (cluster.hasPriority) {
      // Walk back through every affected neighbor. The draft is a fixed obstacle.
      const top = clearDraft(anchor, height)
      let limit = top - cardGap
      for (let i = placed.length - 1; i >= 0; i--) {
        const prev = placed[i]!
        if (prev.top + prev.height <= limit) break
        const fitAbove = (height: number) => {
          let candidate = limit - height
          if (draft !== undefined && candidate < belowDraft)
            candidate = Math.min(candidate, draft - cardGap - height)
          return candidate
        }
        const min = Math.max(0, prev.anchorTop - maxShift)
        let candidate = fitAbove(prev.height)
        if (candidate < min) {
          prev.collapsed = true
          prev.height = markerHeight
          candidate = fitAbove(markerHeight)
        }
        if (candidate < min) {
          // Preserve order and all IDs in the active card's group navigation.
          cluster.items.unshift(...placed.splice(i).flatMap((entry) => entry.items))
          limit = top - cardGap
          continue
        }
        prev.top = Math.min(prev.top, candidate)
        limit = prev.top - cardGap
      }
      placed.push({ ...cluster, top, height, collapsed })
      continue
    }

    const prev = placed.at(-1)
    const minTop = prev ? prev.top + prev.height + cardGap : 0
    const top = clearDraft(Math.max(anchor, minTop), height)
    if (top - anchor <= maxShift) {
      placed.push({ ...cluster, top, height, collapsed })
    } else if (prev && !prev.hasPriority && minTop > anchor) {
      prev.items.push(...cluster.items)
      prev.collapsed = true
      prev.height = markerHeight
      prev.top = clearDraft(prev.top, markerHeight)
    } else {
      placed.push({
        ...cluster,
        top: clearDraft(Math.max(anchor, minTop), markerHeight),
        height: markerHeight,
        collapsed: true,
      })
    }
  }

  return placed.map((entry): MarginSlot => {
    const ids = entry.items.map((item) => item.id)
    if (entry.items.length === 1 && !entry.collapsed) {
      const only = entry.items[0]!
      return {
        kind: 'thread',
        key: `thread-${only.id}`,
        top: entry.top,
        threadId: only.id,
      }
    }
    if (entry.hasPriority && activeId) {
      const activeIndex = ids.indexOf(activeId)
      if (activeIndex >= 0) {
        return {
          kind: 'thread',
          key: `thread-${activeId}`,
          top: entry.top,
          threadId: activeId,
          groupIds: ids,
          indexInGroup: activeIndex,
          totalInGroup: ids.length,
        }
      }
    }
    return {
      kind: 'group',
      key: `group-${ids[0]}`,
      top: entry.top,
      threadIds: ids,
      label: formatDiscussionsLabel(ids.length),
    }
  })
}
