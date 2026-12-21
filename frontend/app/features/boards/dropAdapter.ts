export interface BoardCardItem {
  column_id: string
  entity_type: string
  entity_id: string
  rank_key: string
  sprint_id: string | null
  updated_at: string
  position_version: string
  title?: string
}

export interface BoardColumnItem {
  column_id: string
  title: string
  rank_key: string
  linked_stage_id: string | null
  wip_limit_soft: number | null
  wip_limit_hard: number | null
  is_default_unplanned: boolean
  is_terminal_done: boolean
  card_count: number
  sum_minor: number | null
  masked_rows_count: number
  redacted: boolean
}

export interface BoardMoveSnapshot {
  cardId: string
  fromColumnId: string
  fromIndex: number
  positionVersion: string
  prevRankKey: string | null
  nextRankKey: string | null
  scrollTop: number
  scrollLeft: number
  focusSelector: string | null
}

export interface BoardMoveCommandPayload {
  boardId: string
  entityType: string
  entityId: string
  targetColumnId: string
  prevRankKey: string | null
  nextRankKey: string | null
  expectedVersion: string
}

export type MoveInputMethod = 'mouse' | 'keyboard' | 'touch' | 'menu'

export function captureMoveSnapshot(
  card: BoardCardItem,
  columnCards: readonly BoardCardItem[],
  scrollContainer?: HTMLElement | null,
): BoardMoveSnapshot {
  const fromIndex = columnCards.findIndex((item) => item.entity_id === card.entity_id)
  const prevRankKey = fromIndex > 0 ? columnCards[fromIndex - 1]?.rank_key ?? null : null
  const nextRankKey = fromIndex >= 0 && fromIndex < columnCards.length - 1
    ? columnCards[fromIndex + 1]?.rank_key ?? null
    : null

  return {
    cardId: card.entity_id,
    fromColumnId: card.column_id,
    fromIndex,
    positionVersion: card.position_version,
    prevRankKey,
    nextRankKey,
    scrollTop: scrollContainer?.scrollTop ?? 0,
    scrollLeft: scrollContainer?.scrollLeft ?? 0,
    focusSelector: `[data-board-card="${card.entity_id}"]`,
  }
}

export function restoreMoveSnapshot(
  snapshot: BoardMoveSnapshot,
  scrollContainer?: HTMLElement | null,
  root?: ParentNode | null,
): void {
  if (scrollContainer) {
    scrollContainer.scrollTop = snapshot.scrollTop
    scrollContainer.scrollLeft = snapshot.scrollLeft
  }
  if (snapshot.focusSelector && root) {
    const el = root.querySelector<HTMLElement>(snapshot.focusSelector)
    if (el && el.isConnected) {
      el.focus({ preventScroll: true })
    }
  }
}

export function buildMoveCommandPayload(
  boardId: string,
  card: BoardCardItem,
  targetColumnId: string,
  targetIndex: number,
  targetColumnCards: readonly BoardCardItem[],
): BoardMoveCommandPayload {
  const siblings = targetColumnCards.filter((item) => item.entity_id !== card.entity_id)
  const clampedIndex = Math.max(0, Math.min(siblings.length, targetIndex))
  const prevRankKey = clampedIndex > 0 ? siblings[clampedIndex - 1]?.rank_key ?? null : null
  const nextRankKey = clampedIndex < siblings.length ? siblings[clampedIndex]?.rank_key ?? null : null

  return {
    boardId,
    entityType: card.entity_type,
    entityId: card.entity_id,
    targetColumnId,
    prevRankKey,
    nextRankKey,
    expectedVersion: card.position_version,
  }
}

export interface BoardDropAdapterOptions {
  gestureEnabled?: boolean
  onMoveRequest: (
    cardId: string,
    targetColumnId: string,
    targetIndex: number,
    method: MoveInputMethod,
  ) => void
}

export function createBoardDropAdapter(options: BoardDropAdapterOptions) {
  let draggedCardId: string | null = null
  const gestureEnabled = options.gestureEnabled ?? true

  function onDragStart(cardId: string, event: DragEvent): void {
    if (!gestureEnabled) return
    draggedCardId = cardId
    if (event.dataTransfer) {
      event.dataTransfer.effectAllowed = 'move'
      event.dataTransfer.setData('text/plain', cardId)
    }
  }

  function onDragOver(event: DragEvent): void {
    if (!gestureEnabled) return
    event.preventDefault()
    if (event.dataTransfer) {
      event.dataTransfer.dropEffect = 'move'
    }
  }

  function onDrop(targetColumnId: string, targetIndex: number, event: DragEvent): void {
    if (!gestureEnabled) return
    event.preventDefault()
    const cardId = draggedCardId || event.dataTransfer?.getData('text/plain') || ''
    draggedCardId = null
    if (cardId) {
      options.onMoveRequest(cardId, targetColumnId, targetIndex, 'mouse')
    }
  }

  function onTouchDrop(cardId: string, targetColumnId: string, targetIndex: number): void {
    if (!gestureEnabled) return
    options.onMoveRequest(cardId, targetColumnId, targetIndex, 'touch')
  }

  function onKeyboardMove(cardId: string, targetColumnId: string, targetIndex: number): void {
    options.onMoveRequest(cardId, targetColumnId, targetIndex, 'keyboard')
  }

  function onMenuMove(cardId: string, targetColumnId: string, targetIndex: number): void {
    options.onMoveRequest(cardId, targetColumnId, targetIndex, 'menu')
  }

  return {
    gestureEnabled,
    onDragStart,
    onDragOver,
    onDrop,
    onTouchDrop,
    onKeyboardMove,
    onMenuMove,
  }
}
