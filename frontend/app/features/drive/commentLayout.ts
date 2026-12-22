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
    if (last && Math.abs(item.top - last.anchorTop) <= lineThreshold) {
      last.items.push(item)
      if (item.id === activeId) {
        last.hasPriority = true
        last.height = h
      } else if (!last.hasPriority && last.items.length === 1) {
        last.height = h
      }
    } else {
      clusters.push({
        items: [item],
        anchorTop: item.top,
        height: item.id === activeId ? h : h,
        hasPriority: item.id === activeId,
      })
    }
  }

  // Merge clusters that would collide beyond `maxShift`.
  // Priority (active or draft) stays anchored at its exact line coordinate.
  const placed: Array<Cluster & { top: number; collapsed: boolean }> = []
  const draftRange =
    options.draftTop !== undefined
      ? {
          top: options.draftTop,
          bottom: options.draftTop + (options.draftHeight ?? defaultHeight),
        }
      : undefined

  for (const cluster of clusters) {
    const isGroup = cluster.items.length > 1
    const baseHeight = cluster.hasPriority
      ? cluster.height
      : isGroup
        ? 40
        : cluster.height

    let desiredTop = Math.max(0, cluster.anchorTop)

    // Keep clear of draft card if present and this cluster is not active.
    if (draftRange && !cluster.hasPriority) {
      const overlapsDraft =
        desiredTop < draftRange.bottom + cardGap &&
        desiredTop + baseHeight + cardGap > draftRange.top
      if (overlapsDraft) {
        const pushDown = draftRange.bottom + cardGap
        if (pushDown - cluster.anchorTop <= maxShift) {
          desiredTop = pushDown
        }
      }
    }

    const prev = placed[placed.length - 1]
    if (!prev) {
      placed.push({ ...cluster, top: desiredTop, height: baseHeight, collapsed: isGroup && !cluster.hasPriority })
      continue
    }

    const minTop = prev.top + prev.height + cardGap
    if (desiredTop >= minTop) {
      placed.push({ ...cluster, top: desiredTop, height: baseHeight, collapsed: isGroup && !cluster.hasPriority })
      continue
    }

    const shiftNeeded = minTop - cluster.anchorTop
    if (cluster.hasPriority) {
      // Active cluster stays pinned at its anchor line.
      // Try nudging previous cluster up within maxShift; otherwise collapse it into a compact marker.
      const prevNeeded = prev.top + prev.height + cardGap - desiredTop
      if (prev.top - prevNeeded >= 0 && cluster.anchorTop - (prev.top - prevNeeded) <= maxShift + prev.height + cardGap && prevNeeded <= maxShift) {
        prev.top = Math.max(0, prev.top - prevNeeded)
      } else {
        prev.collapsed = true
        prev.height = 40
        const retryPrevTop = desiredTop - cardGap - prev.height
        prev.top = Math.max(0, Math.min(prev.top, retryPrevTop))
      }
      // If still overlapping after collapsing prev, merge prev items into this priority cluster's group nav.
      if (prev.top + prev.height + cardGap > desiredTop) {
        const mergedItems = [...prev.items, ...cluster.items].sort(compareAnchors)
        placed[placed.length - 1] = {
          items: mergedItems,
          anchorTop: desiredTop,
          top: desiredTop,
          height: baseHeight,
          hasPriority: true,
          collapsed: false,
        }
      } else {
        placed.push({ ...cluster, top: desiredTop, height: baseHeight, collapsed: false })
      }
      continue
    }

    if (shiftNeeded <= maxShift) {
      placed.push({ ...cluster, top: minTop, height: baseHeight, collapsed: isGroup })
      continue
    }

    // Beyond maxShift: collapse into a compact group marker (merging with previous if prev is not priority).
    if (!prev.hasPriority) {
      const mergedItems = [...prev.items, ...cluster.items].sort(compareAnchors)
      prev.items = mergedItems
      prev.collapsed = true
      prev.height = 40
    } else {
      placed.push({
        ...cluster,
        top: minTop,
        height: 40,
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
