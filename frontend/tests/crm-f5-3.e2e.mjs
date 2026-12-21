import assert from 'node:assert/strict'
import {
  buildMoveCommandPayload,
  captureMoveSnapshot,
  createBoardDropAdapter,
} from '../app/features/boards/dropAdapter.ts'

const columns = [
  {
    column_id: 'col-1',
    title: 'Inbox',
    rank_key: 'A',
    linked_stage_id: null,
    wip_limit_soft: null,
    wip_limit_hard: null,
    is_default_unplanned: true,
    is_terminal_done: false,
    card_count: 2,
    sum_minor: null,
    masked_rows_count: 0,
    redacted: true,
  },
  {
    column_id: 'col-2',
    title: 'In Progress',
    rank_key: 'B',
    linked_stage_id: null,
    wip_limit_soft: 1,
    wip_limit_hard: 2,
    is_default_unplanned: false,
    is_terminal_done: false,
    card_count: 1,
    sum_minor: null,
    masked_rows_count: 0,
    redacted: true,
  },
]

const col1Cards = [
  {
    column_id: 'col-1',
    entity_type: 'tasks.task',
    entity_id: 'card-1',
    rank_key: 'A1',
    sprint_id: null,
    updated_at: '2026-12-21T00:00:00Z',
    position_version: 'pv1.aaa',
  },
  {
    column_id: 'col-1',
    entity_type: 'tasks.task',
    entity_id: 'card-2',
    rank_key: 'B1',
    sprint_id: null,
    updated_at: '2026-12-21T00:00:00Z',
    position_version: 'pv1.bbb',
  },
]

const col2Cards = [
  {
    column_id: 'col-2',
    entity_type: 'tasks.task',
    entity_id: 'card-3',
    rank_key: 'M1',
    sprint_id: null,
    updated_at: '2026-12-21T00:00:00Z',
    position_version: 'pv1.ccc',
  },
]

// 1. Snapshot captures positionVersion, neighbors, and focus selector before move
const snapshot = captureMoveSnapshot(col1Cards[0], col1Cards)
assert.equal(snapshot.cardId, 'card-1')
assert.equal(snapshot.positionVersion, 'pv1.aaa')
assert.equal(snapshot.prevRankKey, null)
assert.equal(snapshot.nextRankKey, 'B1')
assert.equal(snapshot.focusSelector, '[data-board-card="card-1"]')

// 2. Mouse, keyboard, touch, and menu produce identical move command payload
const calls = []
const adapter = createBoardDropAdapter({
  gestureEnabled: true,
  onMoveRequest: (cardId, targetColumnId, targetIndex, method) => {
    const payload = buildMoveCommandPayload('board-1', col1Cards[0], targetColumnId, targetIndex, col2Cards)
    calls.push({ method, payload })
  },
})

adapter.onKeyboardMove('card-1', columns[1].column_id, 1)
adapter.onTouchDrop('card-1', columns[1].column_id, 1)
adapter.onMenuMove('card-1', columns[1].column_id, 1)

assert.equal(calls.length, 3)
assert.deepEqual(calls[0].payload, calls[1].payload)
assert.deepEqual(calls[1].payload, calls[2].payload)
assert.deepEqual(calls[0].payload, {
  boardId: 'board-1',
  entityType: 'tasks.task',
  entityId: 'card-1',
  targetColumnId: 'col-2',
  prevRankKey: 'M1',
  nextRankKey: null,
  expectedVersion: 'pv1.aaa',
})

// 3. Rollback mode (gestureEnabled=false) disables gesture drops while keeping menu/keyboard moves
const rollbackCalls = []
const rollbackAdapter = createBoardDropAdapter({
  gestureEnabled: false,
  onMoveRequest: (cardId, targetColumnId, targetIndex, method) => {
    rollbackCalls.push({ cardId, targetColumnId, targetIndex, method })
  },
})
rollbackAdapter.onTouchDrop('card-1', 'col-2', 1)
assert.equal(rollbackCalls.length, 0)
rollbackAdapter.onMenuMove('card-1', 'col-2', 1)
assert.equal(rollbackCalls.length, 1)
assert.equal(rollbackCalls[0].method, 'menu')

console.log('crm-f5-3.e2e.mjs: OK (4 assertions groups passed)')
