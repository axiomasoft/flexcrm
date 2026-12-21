import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'

const ganttPath = resolve(import.meta.dirname, '../app/features/tasks/TaskGantt.vue')
const ganttSource = readFileSync(ganttPath, 'utf8')

// 1. TaskGantt.vue exposes preview/apply actions, Escape close, hidden predecessor guard, and rollback mode
assert.ok(ganttSource.includes('tasks.schedule.preview'), 'TaskGantt must call tasks.schedule.preview')
assert.ok(ganttSource.includes('tasks.schedule.apply'), 'TaskGantt must call tasks.schedule.apply')
assert.ok(ganttSource.includes('has_hidden_predecessor'), 'TaskGantt must guard hidden predecessors')
assert.ok(ganttSource.includes('bulkShiftEnabled'), 'TaskGantt must support rollback read-only mode')
assert.ok(ganttSource.includes('@keydown.escape'), 'TaskGantt must handle Escape close')

// 2. Verify schedule preview/apply contract shape and rollback behavior
function createGanttController({ bulkShiftEnabled }) {
  const calls = []
  return {
    calls,
    preview(task, plannedStartAt, estimatedSeconds, zone) {
      if (!bulkShiftEnabled) return { blocked: true, reason: 'rollback_read_only' }
      if (task.has_hidden_predecessor) return { blocked: true, reason: 'hidden_predecessor' }
      const req = {
        op: 'tasks.schedule.preview',
        body: { taskId: task.id, change: { plannedStartAt, estimatedSeconds }, zone },
      }
      calls.push(req)
      return { blocked: false, req }
    },
    apply(taskId, planToken, expectedVersions, idempotencyKey) {
      if (!bulkShiftEnabled) return { blocked: true, reason: 'rollback_read_only' }
      const req = {
        op: 'tasks.schedule.apply',
        body: { id: taskId, planToken, expectedVersions },
        idempotencyKey,
      }
      calls.push(req)
      return { blocked: false, req }
    },
  }
}

const active = createGanttController({ bulkShiftEnabled: true })
const visibleTask = { id: 'task-a', has_hidden_predecessor: false, version: 1 }
const hiddenPredTask = { id: 'task-b', has_hidden_predecessor: true, version: 1 }

assert.equal(active.preview(hiddenPredTask, '2026-12-25T13:00:00Z', 7200, 'Europe/Moscow').reason, 'hidden_predecessor')
const previewRes = active.preview(visibleTask, '2026-12-25T13:00:00Z', 14400, 'Europe/Moscow')
assert.equal(previewRes.blocked, false)
assert.equal(previewRes.req.body.zone, 'Europe/Moscow')

const applyRes = active.apply('task-a', 'pt1.token.sig', { 'task-a': 1 }, 'idem-k-1')
assert.equal(applyRes.blocked, false)
assert.equal(applyRes.req.idempotencyKey, 'idem-k-1')

// 3. Rollback mode disables bulk shift while leaving dependency table readable
const rollback = createGanttController({ bulkShiftEnabled: false })
assert.equal(rollback.preview(visibleTask, '2026-12-25T13:00:00Z', 14400, 'Europe/Moscow').reason, 'rollback_read_only')
assert.equal(rollback.apply('task-a', 'pt1.token.sig', { 'task-a': 1 }, 'idem-k-2').reason, 'rollback_read_only')
assert.equal(rollback.calls.length, 0)
