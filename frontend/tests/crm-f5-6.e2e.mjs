import assert from 'node:assert/strict'
import {
  acknowledgeReceipt,
  applyLocalGesture,
  applyRemoteUpdate,
  attachTaskLink,
  createCanvasSession,
  exportSessionScene,
  requestFollowLeader,
  undoLocalUncommitted,
} from '../app/features/canvas/sceneSession.ts'

// 1. Two authors edit different shapes and converge; delete wins over late move
const stickyA = '01950000-0000-7000-8000-000000000011'
const stickyB = '01950000-0000-7000-8000-000000000012'
const initial = {
  schemaVersion: 1,
  objects: [
    { id: stickyA, kind: 'sticky', x: 10, y: 20, text: 'A' },
    { id: stickyB, kind: 'sticky', x: 100, y: 20, text: 'B' },
  ],
}

const session = createCanvasSession(initial, 'rev-1', 1)
assert.equal(applyLocalGesture(session, stickyA, { x: 50 }, 'g-1'), true)
assert.equal(session.pendingQueue.length, 1)
assert.equal(applyRemoteUpdate(session, 1, stickyB, { y: 80 }), true)

// Local undo reverts only uncommitted local gesture g-1, never remote edit to stickyB
assert.equal(undoLocalUncommitted(session), true)
assert.equal(session.objects.get(stickyA)?.x, 10)
assert.equal(session.objects.get(stickyB)?.y, 80)

// Confirmed gesture cannot be undone locally
assert.equal(applyLocalGesture(session, stickyA, { x: 60 }, 'g-2'), true)
acknowledgeReceipt(session, { gestureId: 'g-2', revisionId: 'rev-2', checkpointVersion: 2 })
assert.equal(undoLocalUncommitted(session), false)
assert.equal(session.objects.get(stickyA)?.x, 60)

// Delete wins over late nested-field move
assert.equal(applyRemoteUpdate(session, 1, stickyB, null), true)
assert.equal(applyRemoteUpdate(session, 1, stickyB, { x: 999 }), false)
assert.equal(session.objects.has(stickyB), false)

// Attach neutral logical task link to live stickyA, reject for deleted stickyB
assert.equal(attachTaskLink(session, stickyA, '01950000-0000-7000-8000-000000000099'), true)
assert.equal(attachTaskLink(session, stickyB, '01950000-0000-7000-8000-000000000099'), false)

// Follow-mode is deferred and disabled
assert.equal(requestFollowLeader(session, 'user-2'), false)

const exported = exportSessionScene(session)
assert.equal(exported.objects.length, 1)
assert.equal(exported.objects[0].id, stickyA)

console.log(JSON.stringify({ ok: true, card: 'F5.6', verified: ['convergence', 'local_undo_only', 'delete_wins_late_move', 'neutral_task_link', 'follow_mode_disabled'] }))
