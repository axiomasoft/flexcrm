<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue'
import { FxAlert } from '~/components/ui'
import FxAvatar from '~/components/ui/FxAvatar.vue'
import FxButton from '~/components/ui/FxButton.vue'
import FxIcon from '~/components/ui/FxIcon.vue'
import { FxBadge, FxTag } from '~/components/ui/controls'
import { localDate } from '~/composables/useWorkspace'
import { ApiError } from '~/core/contracts/problem.contracts'
import type { Task } from '~/core/contracts/workspace'
import {
  captureTaskMoveSnapshot,
  computeTargetDueDate,
  formatDuePreview,
  fromDatetimeLocalValue,
  groupTasksByDeadline,
  groupTasksByStage,
  resolveDeadlineBucket,
  resolveStageTransition,
  restoreTaskMoveSnapshot,
  toDatetimeLocalValue,
  type DeadlineBucketId,
  type StageColumnId,
  type TaskColumn,
  type TaskMoveMethod,
  type TaskMoveSnapshot,
  type TaskReschedulePayload,
  type TaskStageMovePayload,
} from './taskKanban'
import { closed, describeTaskError, overdue, statuses, statusTone, type TaskErrorInfo } from './taskList'

const props = withDefaults(
  defineProps<{
    mode: 'deadlines' | 'kanban'
    tasks: readonly Task[]
    now: number
    canCreate?: boolean
    canMove?: boolean
    name: (id: string) => string
    projectTitle: (id: string | null) => string
    wipLimits?: Partial<Record<StageColumnId, number | null>>
    onMoveStage?: (payload: TaskStageMovePayload) => Promise<void>
    onReschedule?: (payload: TaskReschedulePayload) => Promise<void>
    onReload?: () => Promise<void>
  }>(),
  {
    canCreate: false,
    canMove: true,
    wipLimits: undefined,
    onMoveStage: undefined,
    onReschedule: undefined,
    onReload: undefined,
  },
)

const emit = defineEmits<{
  openTask: [id: string, trigger?: HTMLElement]
  quickCreate: [hint: { dueAt?: number | null; status?: StageColumnId }]
}>()

const boardRoot = ref<HTMLElement | null>(null)
const busy = ref(false)
const moveError = ref<TaskErrorInfo | null>(null)
const moveNotice = ref<{ text: string; taskId?: string } | null>(null)
const draggedTaskId = ref<string | null>(null)
const dropTargetColumnId = ref<string | null>(null)

// Optimistic local overrides while a move request is in flight; cleared on settle or rollback.
const localOverrides = ref<Map<string, { status?: string; due_at?: string | null }>>(new Map())

// Inline move menu state (non-mouse alternative)
const menuTaskId = ref<string | null>(null)
const menuTargetColumnId = ref<string>('')
const menuCustomDate = ref<string>('')
const menuSnapshot = ref<TaskMoveSnapshot | null>(null)

// Deadline change confirmation preview (shown before committing any due date change)
const pendingDeadlineMove = ref<{
  task: Task
  fromBucket: DeadlineBucketId
  targetBucket: DeadlineBucketId
  newDueAt: string | null
  method: TaskMoveMethod
  snapshot: TaskMoveSnapshot
} | null>(null)

// Mobile active column index
const mobileColumnId = ref<string>('')
let touchStartX: number | null = null
let touchStartY: number | null = null

const effectiveTasks = computed<Task[]>(() => {
  if (!localOverrides.value.size) return [...props.tasks]
  return props.tasks.map((task) => {
    const patch = localOverrides.value.get(task.id)
    return patch ? { ...task, ...patch } : task
  })
})

const columns = computed<TaskColumn[]>(() => {
  if (props.mode === 'deadlines') {
    return groupTasksByDeadline(effectiveTasks.value, props.now)
  }
  return groupTasksByStage(effectiveTasks.value, props.wipLimits)
})

const targetColumnOptions = computed(() =>
  columns.value.filter((col) => col.canDropTarget),
)

const activeMobileColumnId = computed(() => {
  if (mobileColumnId.value && columns.value.some((c) => c.id === mobileColumnId.value)) {
    return mobileColumnId.value
  }
  const firstNonEmpty = columns.value.find((c) => c.tasks.length > 0)
  return firstNonEmpty?.id ?? columns.value[0]?.id ?? ''
})

watch(
  () => props.mode,
  () => {
    clearInteractions()
    mobileColumnId.value = ''
  },
)

function clearInteractions() {
  menuTaskId.value = null
  menuTargetColumnId.value = ''
  menuCustomDate.value = ''
  menuSnapshot.value = null
  pendingDeadlineMove.value = null
  draggedTaskId.value = null
  dropTargetColumnId.value = null
  moveError.value = null
  moveNotice.value = null
}

function getColumnOfTask(taskId: string): { column: TaskColumn; index: number } | null {
  for (const column of columns.value) {
    const index = column.tasks.findIndex((t) => t.id === taskId)
    if (index >= 0) return { column, index }
  }
  return null
}

function findOriginalTask(taskId: string): Task | undefined {
  return props.tasks.find((t) => t.id === taskId)
}

function setLocalOverride(taskId: string, patch: { status?: string; due_at?: string | null }) {
  const next = new Map(localOverrides.value)
  next.set(taskId, patch)
  localOverrides.value = next
}

function removeLocalOverride(taskId: string) {
  if (!localOverrides.value.has(taskId)) return
  const next = new Map(localOverrides.value)
  next.delete(taskId)
  localOverrides.value = next
}

function previewNewDueForMenu(): { valid: boolean; iso: string | null } {
  if (menuCustomDate.value.trim()) {
    const parsed = fromDatetimeLocalValue(menuCustomDate.value)
    if (!parsed || Date.parse(parsed) < props.now) return { valid: false, iso: null }
    return { valid: true, iso: parsed }
  }
  const bucket = menuTargetColumnId.value as DeadlineBucketId
  if (bucket === 'no_date') return { valid: true, iso: null }
  const computedDue = computeTargetDueDate(bucket, props.now)
  if (computedDue === undefined) return { valid: false, iso: null }
  return { valid: true, iso: computedDue }
}

const menuDeadlinePreview = computed(() => {
  if (props.mode !== 'deadlines' || !menuTaskId.value) return null
  const task = findOriginalTask(menuTaskId.value)
  if (!task) return null
  const next = previewNewDueForMenu()
  return {
    from: formatDuePreview(task.due_at),
    to: next.valid ? formatDuePreview(next.iso) : 'Некорректная дата',
    valid: next.valid,
    iso: next.iso,
  }
})

function openMoveMenu(task: Task): void {
  if (busy.value || !props.canMove) return
  const location = getColumnOfTask(task.id)
  menuTaskId.value = task.id
  menuSnapshot.value = captureTaskMoveSnapshot(
    task,
    location?.column.id ?? (props.mode === 'deadlines' ? resolveDeadlineBucket(task, props.now) : task.status),
    location?.index ?? 0,
    boardRoot.value,
  )
  pendingDeadlineMove.value = null
  moveError.value = null
  moveNotice.value = null

  if (props.mode === 'deadlines') {
    const currentBucket = resolveDeadlineBucket(task, props.now)
    if (targetColumnOptions.value.some((col) => col.id === currentBucket)) {
      menuTargetColumnId.value = currentBucket
      menuCustomDate.value = toDatetimeLocalValue(task.due_at)
    } else {
      menuTargetColumnId.value = targetColumnOptions.value[0]?.id ?? 'no_date'
      onMenuBucketChange()
    }
  } else {
    menuTargetColumnId.value = task.status
    menuCustomDate.value = ''
  }
}

function onMenuDateChange(task: Task) {
  const due_at = fromDatetimeLocalValue(menuCustomDate.value)
  if (due_at === undefined) return
  const bucket = resolveDeadlineBucket({ ...task, due_at }, props.now)
  if (targetColumnOptions.value.some(col => col.id === bucket)) menuTargetColumnId.value = bucket
}

function onMenuBucketChange(): void {
  if (props.mode !== 'deadlines') return
  const bucket = menuTargetColumnId.value as DeadlineBucketId
  const iso = computeTargetDueDate(bucket, props.now)
  menuCustomDate.value = iso ? toDatetimeLocalValue(iso) : ''
}

function closeMoveMenu(restoreFocus = true): void {
  const prevId = menuTaskId.value
  const snap = menuSnapshot.value
  menuTaskId.value = null
  menuTargetColumnId.value = ''
  menuCustomDate.value = ''
  menuSnapshot.value = null
  if (!restoreFocus) return
  void nextTick(() => {
    if (snap) {
      restoreTaskMoveSnapshot(
        { ...snap, focusSelector: `[data-move-trigger="${prevId ?? snap.taskId}"]` },
        boardRoot.value,
        boardRoot.value,
      )
    } else if (prevId && boardRoot.value) {
      boardRoot.value.querySelector<HTMLElement>(`[data-move-trigger="${prevId}"]`)?.focus({ preventScroll: true })
    }
  })
}

async function executeStageMove(
  task: Task,
  targetStatus: StageColumnId,
  method: TaskMoveMethod,
  providedSnapshot?: TaskMoveSnapshot,
): Promise<void> {
  if (busy.value || !props.canMove) return
  const location = getColumnOfTask(task.id)
  const snapshot = providedSnapshot ?? captureTaskMoveSnapshot(
    task,
    location?.column.id ?? task.status,
    location?.index ?? 0,
    boardRoot.value,
  )

  const resolution = resolveStageTransition(task, targetStatus)
  if (resolution.kind === 'noop') {
    closeMoveMenu(false)
    return
  }
  if (resolution.kind === 'requires_panel' || resolution.kind === 'unsupported') {
    moveError.value = null
    moveNotice.value = { text: resolution.reason, taskId: task.id }
    closeMoveMenu(false)
    await nextTick()
    restoreTaskMoveSnapshot(snapshot, boardRoot.value, boardRoot.value)
    return
  }

  busy.value = true
  moveError.value = null
  moveNotice.value = null
  menuTaskId.value = null
  menuSnapshot.value = null
  setLocalOverride(task.id, { status: targetStatus })

  try {
    if (props.onMoveStage) {
      await props.onMoveStage({
        task,
        fromStatus: task.status as StageColumnId,
        targetStatus,
        action: resolution.action,
        method,
        snapshot,
      })
    }
    removeLocalOverride(task.id)
    mobileColumnId.value = targetStatus
  } catch (err) {
    removeLocalOverride(task.id)
    moveError.value = describeTaskError(err, 'Не удалось перенести задачу на выбранную стадию.')
    if (props.onReload) {
      try {
        await props.onReload()
      } catch {
        // Preserve original move error so user understands why the card reverted.
      }
    }
    await nextTick()
    restoreTaskMoveSnapshot(snapshot, boardRoot.value, boardRoot.value)
  } finally {
    busy.value = false
  }
}

function requestDeadlineMove(
  task: Task,
  targetBucket: DeadlineBucketId,
  newDueAt: string | null,
  method: TaskMoveMethod,
  providedSnapshot?: TaskMoveSnapshot,
  skipPreview = false,
): void {
  if (busy.value || !props.canMove) return
  if (targetBucket === 'overdue' || targetBucket === 'closed_past') {
    moveNotice.value = {
      text: 'Нельзя перенести задачу в «Просрочено». Выберите будущую дату или «Без срока».',
      taskId: task.id,
    }
    return
  }
  const location = getColumnOfTask(task.id)
  const snapshot = providedSnapshot ?? captureTaskMoveSnapshot(
    task,
    location?.column.id ?? resolveDeadlineBucket(task, props.now),
    location?.index ?? 0,
    boardRoot.value,
  )
  const fromBucket = resolveDeadlineBucket(task, props.now)

  if (task.due_at === newDueAt && fromBucket === targetBucket) {
    closeMoveMenu(false)
    return
  }

  moveError.value = null
  moveNotice.value = null

  if (skipPreview) {
    void commitDeadlineMove({ task, fromBucket, targetBucket, newDueAt, method, snapshot })
    return
  }

  menuTaskId.value = null
  menuSnapshot.value = null
  pendingDeadlineMove.value = {
    task,
    fromBucket,
    targetBucket,
    newDueAt,
    method,
    snapshot,
  }
}

function cancelDeadlinePreview(): void {
  const pending = pendingDeadlineMove.value
  pendingDeadlineMove.value = null
  if (!pending) return
  void nextTick(() => {
    restoreTaskMoveSnapshot(pending.snapshot, boardRoot.value, boardRoot.value)
  })
}

async function confirmDeadlinePreview(): Promise<void> {
  const pending = pendingDeadlineMove.value
  if (!pending) return
  pendingDeadlineMove.value = null
  await commitDeadlineMove(pending)
}

async function commitDeadlineMove(payload: TaskReschedulePayload): Promise<void> {
  if (busy.value || !props.canMove) return
  busy.value = true
  moveError.value = null
  moveNotice.value = null
  menuTaskId.value = null
  menuSnapshot.value = null
  setLocalOverride(payload.task.id, { due_at: payload.newDueAt })

  try {
    if (!props.onReschedule) {
      throw new ApiError({ status: 501, type: 'about:blank', title: 'Перенос срока не подключён к серверу.' })
    }
    await props.onReschedule(payload)
    removeLocalOverride(payload.task.id)
    mobileColumnId.value = payload.targetBucket
  } catch (err) {
    removeLocalOverride(payload.task.id)
    moveError.value = describeTaskError(err, 'Не удалось изменить срок задачи.')
    if (props.onReload) {
      try {
        await props.onReload()
      } catch {
        // Keep moveError visible.
      }
    }
    await nextTick()
    restoreTaskMoveSnapshot(payload.snapshot, boardRoot.value, boardRoot.value)
  } finally {
    busy.value = false
  }
}

function confirmMenuMove(task: Task): void {
  if (!menuTargetColumnId.value) return
  const snapshot = menuSnapshot.value ?? undefined
  if (props.mode === 'kanban') {
    void executeStageMove(task, menuTargetColumnId.value as StageColumnId, 'menu', snapshot)
    return
  }
  const preview = previewNewDueForMenu()
  if (!preview.valid) {
    moveError.value = {
      status: 422,
      code: 'invalid_due_date',
      retryable: false,
      refreshRecommended: false,
      message: 'Укажите корректную дату и время срока.',
    }
    return
  }
  const targetBucket = resolveDeadlineBucket({ ...task, due_at: preview.iso }, props.now)
  // In menu mode the user has already seen the live preview inside the menu dialog.
  requestDeadlineMove(task, targetBucket, preview.iso, 'menu', snapshot, true)
}

function handleMoveRequest(task: Task, targetColumnId: string, method: TaskMoveMethod): void {
  if (props.mode === 'kanban') {
    void executeStageMove(task, targetColumnId as StageColumnId, method)
    return
  }
  const bucket = targetColumnId as DeadlineBucketId
  const targetDue = computeTargetDueDate(bucket, props.now)
  if (targetDue === undefined) {
    moveNotice.value = {
      text: 'Нельзя перенести задачу в «Просрочено». Выберите будущую дату или «Без срока».',
      taskId: task.id,
    }
    return
  }
  requestDeadlineMove(task, bucket, targetDue, method)
}

// Drag & Drop handlers
function onDragStart(task: Task, event: DragEvent): void {
  if (busy.value || !props.canMove) {
    event.preventDefault()
    return
  }
  draggedTaskId.value = task.id
  if (event.dataTransfer) {
    event.dataTransfer.effectAllowed = 'move'
    event.dataTransfer.setData('text/plain', task.id)
  }
}

function onDragOver(column: TaskColumn, event: DragEvent): void {
  if (!props.canMove || busy.value || !column.canDropTarget) return
  event.preventDefault()
  dropTargetColumnId.value = column.id
  if (event.dataTransfer) {
    event.dataTransfer.dropEffect = 'move'
  }
}

function onDragLeave(column: TaskColumn): void {
  if (dropTargetColumnId.value === column.id) {
    dropTargetColumnId.value = null
  }
}

function onDrop(column: TaskColumn, event: DragEvent): void {
  if (!props.canMove || busy.value) return
  event.preventDefault()
  const taskId = draggedTaskId.value || event.dataTransfer?.getData('text/plain') || ''
  draggedTaskId.value = null
  dropTargetColumnId.value = null
  if (!taskId) return
  const task = findOriginalTask(taskId)
  if (!task) return
  if (!column.canDropTarget) {
    if (column.id !== 'overdue') return
    moveNotice.value = {
      text: 'Нельзя перенести задачу в «Просрочено». Выберите будущую дату или «Без срока».',
      taskId: task.id,
    }
    return
  }
  handleMoveRequest(task, column.id, 'mouse')
}

function onDragEnd(): void {
  draggedTaskId.value = null
  dropTargetColumnId.value = null
}

// Keyboard navigation directly on cards (Alt + ArrowLeft / ArrowRight, Escape)
function onCardKeydown(task: Task, column: TaskColumn, event: KeyboardEvent): void {
  if (event.key === 'Escape') {
    if (menuTaskId.value === task.id) {
      event.preventDefault()
      closeMoveMenu(true)
    } else if (pendingDeadlineMove.value?.task.id === task.id) {
      event.preventDefault()
      cancelDeadlinePreview()
    }
    return
  }
  if (!event.altKey || !props.canMove || busy.value || closed(task)) return

  const colIdx = columns.value.findIndex((c) => c.id === column.id)
  if (colIdx < 0) return

  const step = event.key === 'ArrowRight' ? 1 : event.key === 'ArrowLeft' ? -1 : 0
  if (!step) return

  let nextIdx = colIdx + step
  while (nextIdx >= 0 && nextIdx < columns.value.length && !columns.value[nextIdx]?.canDropTarget) {
    nextIdx += step
  }
  const targetCol = columns.value[nextIdx]
  if (!targetCol) return

  event.preventDefault()
  handleMoveRequest(task, targetCol.id, 'keyboard')
}

// Mobile touch swipe to switch active column
function onTouchStart(event: TouchEvent): void {
  const touch = event.changedTouches[0]
  if (!touch) return
  touchStartX = touch.clientX
  touchStartY = touch.clientY
}

function onTouchEnd(event: TouchEvent): void {
  if (touchStartX === null || touchStartY === null) return
  const touch = event.changedTouches[0]
  if (!touch) return
  const dx = touch.clientX - touchStartX
  const dy = touch.clientY - touchStartY
  touchStartX = null
  touchStartY = null
  if (Math.abs(dx) < 60 || Math.abs(dx) < Math.abs(dy) * 1.5) return

  const idx = columns.value.findIndex((c) => c.id === activeMobileColumnId.value)
  if (idx < 0) return
  const nextIdx = dx < 0 ? idx + 1 : idx - 1
  const nextCol = columns.value[nextIdx]
  if (nextCol) {
    mobileColumnId.value = nextCol.id
  }
}

function handleQuickCreate(column: TaskColumn): void {
  if (!props.canCreate || !column.canQuickAdd) return
  if (props.mode === 'deadlines') {
    const bucket = column.id as DeadlineBucketId
    const dueIso = computeTargetDueDate(bucket, props.now)
    if (dueIso === undefined) return
    const dueAt = typeof dueIso === 'string' ? Date.parse(dueIso) : null
    emit('quickCreate', { dueAt })
    return
  }
  emit('quickCreate', { status: column.id as StageColumnId })
}

function handleOpenTask(id: string, event: MouseEvent): void {
  const trigger = event.currentTarget instanceof HTMLElement ? event.currentTarget : undefined
  emit('openTask', id, trigger)
}

async function handleReload(): Promise<void> {
  moveError.value = null
  moveNotice.value = null
  if (props.onReload) {
    await props.onReload()
  }
}
</script>

<template>
  <section
    ref="boardRoot"
    class="task-kanban"
    :data-grouping-mode="mode"
    :aria-label="mode === 'deadlines' ? 'Задачи по срокам' : 'Канбан задач по стадиям'"
  >
    <p class="task-kanban__hint">
      <template v-if="mode === 'deadlines'">
        Сгруппировано по крайнему сроку. Задачи без даты собраны в колонке «Без срока».
      </template>
      <template v-else>
        Сгруппировано по стадиям задачи. Перенесите карточку перетаскиванием, Alt + стрелками или через «Переместить».
      </template>
    </p>

    <FxAlert
      v-if="moveError"
      type="error"
      role="alert"
      data-move-error
      :retry-label="onReload ? 'Обновить' : ''"
      @retry="handleReload"
    >
      {{ moveError.message }}
    </FxAlert>

    <FxAlert v-if="moveNotice" type="warning" role="status" data-move-notice>
      <div class="task-kanban__notice-row">
        <span>{{ moveNotice.text }}</span>
        <FxButton
          v-if="moveNotice.taskId"
          size="small"
          secondary
          @click="emit('openTask', moveNotice.taskId!)"
        >
          Открыть задачу
        </FxButton>
      </div>
    </FxAlert>

    <div
      v-if="pendingDeadlineMove"
      class="task-kanban__preview"
      role="dialog"
      aria-label="Подтверждение переноса срока"
      data-deadline-preview
      @keydown.esc.stop.prevent="cancelDeadlinePreview"
    >
      <div class="task-kanban__preview-text">
        <strong>Перенести срок задачи «{{ pendingDeadlineMove.task.title }}»?</strong>
        <span class="task-kanban__preview-dates">
          {{ formatDuePreview(pendingDeadlineMove.task.due_at) }}
          →
          <strong>{{ formatDuePreview(pendingDeadlineMove.newDueAt) }}</strong>
        </span>
      </div>
      <div class="task-kanban__preview-actions">
        <FxButton
          type="primary"
          size="small"
          :disabled="busy"
          data-confirm-deadline-move
          @click="confirmDeadlinePreview"
        >
          Подтвердить перенос
        </FxButton>
        <FxButton
          size="small"
          data-cancel-deadline-move
          @click="cancelDeadlinePreview"
        >
          Отмена
        </FxButton>
      </div>
    </div>

    <nav class="kanban-mobile-switcher" aria-label="Выбор колонки">
      <button
        v-for="col in columns"
        :key="col.id"
        type="button"
        class="kanban-mobile-tab"
        :class="{ 'is-active': col.id === activeMobileColumnId }"
        :aria-pressed="col.id === activeMobileColumnId"
        :data-mobile-col="col.id"
        @click="mobileColumnId = col.id"
      >
        <span>{{ col.title }}</span>
        <FxBadge
          :value="col.tasks.length"
          :type="col.id === 'overdue' && col.tasks.length ? 'error' : 'default'"
          show-zero
        />
      </button>
    </nav>

    <div
      class="kanban-columns"
      role="list"
      @touchstart.passive="onTouchStart"
      @touchend.passive="onTouchEnd"
    >
      <article
        v-for="col in columns"
        :key="col.id"
        class="kanban-column"
        :class="{
          'is-mobile-active': col.id === activeMobileColumnId,
          'is-drop-active': dropTargetColumnId === col.id,
          'is-no-drop': !col.canDropTarget,
        }"
        role="listitem"
        :data-task-column="col.id"
        :data-drop-active="dropTargetColumnId === col.id ? 'true' : undefined"
        @dragover="onDragOver(col, $event)"
        @dragleave="onDragLeave(col)"
        @drop="onDrop(col, $event)"
      >
        <header class="kanban-column__header">
          <div class="kanban-column__title-row">
            <h2 class="kanban-column__title">{{ col.title }}</h2>
            <span
              class="kanban-column__count"
              :class="{ 'is-wip-exceeded': col.wipExceeded }"
              :data-column-count="col.id"
              :data-wip-exceeded="col.wipLimit !== null && col.wipExceeded ? 'true' : undefined"
            >
              {{ col.tasks.length }}<template v-if="col.wipLimit !== null"> / {{ col.wipLimit }}</template>
            </span>
          </div>
          <FxButton
            v-if="canCreate && col.canQuickAdd"
            text
            size="small"
            class="kanban-column__add"
            :data-quick-add="col.id"
            :aria-label="`Добавить задачу в колонку «${col.title}»`"
            @click="handleQuickCreate(col)"
          >
            <template #icon><FxIcon name="plus" :size="14" /></template>
            Добавить
          </FxButton>
        </header>

        <div class="kanban-column__cards">
          <div
            v-for="task in col.tasks"
            :key="task.id"
            class="kanban-card"
            :class="{ 'is-closed': closed(task), 'is-dragging': draggedTaskId === task.id }"
            tabindex="0"
            :draggable="canMove && !busy && !closed(task)"
            :data-task-card="task.id"
            :data-task-status="task.status"
            :data-task-due="task.due_at ?? ''"
            @dragstart="onDragStart(task, $event)"
            @dragend="onDragEnd"
            @keydown="onCardKeydown(task, col, $event)"
          >
            <div class="kanban-card__top">
              <FxButton
                text
                type="primary"
                class="kanban-card__title"
                :data-panel-trigger="`task:${task.id}`"
                @click="handleOpenTask(task.id, $event)"
              >
                <FxIcon
                  v-if="task.priority === 3 && !closed(task)"
                  name="flag"
                  :size="14"
                  class="late"
                />
                <span>{{ task.title }}</span>
              </FxButton>
              <FxTag
                round
                :bordered="false"
                size="small"
                :type="statusTone(task.status)"
                data-card-status
              >
                {{ statuses[task.status] ?? task.status }}
              </FxTag>
            </div>

            <div class="kanban-card__meta">
              <span
                class="kanban-card__due"
                :class="{ late: overdue(task, now) }"
                data-card-due
              >
                <FxIcon name="clock" :size="13" />
                <template v-if="task.due_at">{{ localDate(task.due_at, true) }}</template>
                <template v-else>Без срока</template>
              </span>
              <span class="kanban-card__project">{{ projectTitle(task.project_id) }}</span>
            </div>

            <div class="kanban-card__footer">
              <div class="kanban-card__assignee">
                <FxAvatar :name="name(task.assignee_id)" :size="22" />
                <span>{{ name(task.assignee_id) }}</span>
              </div>
              <FxButton
                v-if="canMove && !closed(task)"
                text
                size="small"
                :disabled="busy"
                :data-move-trigger="task.id"
                :aria-label="`Переместить задачу «${task.title}»`"
                @click="openMoveMenu(task)"
              >
                Переместить
              </FxButton>
            </div>

            <div
              v-if="menuTaskId === task.id"
              class="kanban-move-menu"
              role="dialog"
              :aria-label="mode === 'deadlines' ? 'Изменить срок задачи' : 'Изменить стадию задачи'"
              data-move-menu
              @keydown.esc.stop.prevent="closeMoveMenu(true)"
            >
              <label class="kanban-move-menu__field">
                <span>{{ mode === 'deadlines' ? 'Группа срока' : 'Целевая стадия' }}</span>
                <select
                  v-model="menuTargetColumnId"
                  class="kanban-move-menu__control"
                  data-move-select
                  @change="onMenuBucketChange"
                >
                  <option
                    v-for="opt in targetColumnOptions"
                    :key="opt.id"
                    :value="opt.id"
                  >
                    {{ opt.title }}
                  </option>
                </select>
              </label>

              <label v-if="mode === 'deadlines'" class="kanban-move-menu__field">
                <span>Точная дата и время</span>
                <input
                  v-model="menuCustomDate"
                  type="datetime-local"
                  class="kanban-move-menu__control"
                  data-move-date-input
                  @input="onMenuDateChange(task)"
                />
              </label>

              <div
                v-if="mode === 'deadlines' && menuDeadlinePreview"
                class="kanban-move-menu__preview"
                data-move-date-preview
              >
                <span>{{ menuDeadlinePreview.from }}</span>
                <span>→</span>
                <strong>{{ menuDeadlinePreview.to }}</strong>
              </div>

              <div class="kanban-move-menu__actions">
                <FxButton
                  type="primary"
                  size="small"
                  :disabled="busy || (mode === 'deadlines' && !menuDeadlinePreview?.valid)"
                  data-confirm-move
                  @click="confirmMenuMove(task)"
                >
                  Применить
                </FxButton>
                <FxButton
                  text
                  size="small"
                  data-cancel-move
                  @click="closeMoveMenu(true)"
                >
                  Отмена
                </FxButton>
              </div>
            </div>
          </div>

          <div
            v-if="!col.tasks.length"
            class="kanban-column__empty"
            data-empty-column
          >
            {{ col.canDropTarget ? 'Нет задач. Перетащите карточку сюда.' : 'Нет задач' }}
          </div>
        </div>
      </article>
    </div>
  </section>
</template>

<style scoped lang="scss">
.task-kanban {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-sm);
  min-width: 0;
}
.task-kanban__hint {
  margin: 0;
  font-size: var(--text-xs);
  color: var(--color-text-muted);
}
.task-kanban__notice-row {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
}
.task-kanban__preview {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs) var(--spacing-sm);
  padding: var(--spacing-xs) var(--spacing-sm);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
}
.task-kanban__preview-text {
  display: flex;
  flex-direction: column;
  gap: 2px;
  font-size: var(--text-sm);
}
.task-kanban__preview-dates {
  color: var(--color-text-muted);
}
.task-kanban__preview-actions {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
}
.kanban-mobile-switcher {
  display: none;
  gap: var(--spacing-2xs);
  overflow-x: auto;
  padding-bottom: 4px;
}
.kanban-mobile-tab {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex: 0 0 auto;
  min-height: var(--layout-touch-target, 40px);
  padding: 6px 12px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-default);
  color: var(--color-text);
  font-size: var(--text-sm);
  cursor: pointer;
}
.kanban-mobile-tab.is-active {
  border-color: var(--color-focus-ring);
  background: var(--color-bg-subtle);
  font-weight: 600;
}
.kanban-columns {
  display: flex;
  align-items: flex-start;
  gap: var(--spacing-sm);
  overflow-x: auto;
  padding-bottom: var(--spacing-xs);
}
.kanban-column {
  flex: 0 0 276px;
  min-width: 248px;
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  padding: var(--spacing-xs);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-bg-subtle);
  transition: border-color 120ms ease;
}
.kanban-column.is-drop-active {
  border-color: var(--color-focus-ring);
  outline: 2px dashed var(--color-focus-ring);
  outline-offset: -2px;
}
.kanban-column__header {
  display: flex;
  flex-direction: column;
  gap: 4px;
}
.kanban-column__title-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--spacing-xs);
}
.kanban-column__title {
  margin: 0;
  font-size: var(--text-sm);
  font-weight: 600;
  color: var(--color-text);
}
.kanban-column__count {
  font-size: var(--text-xs);
  font-weight: 600;
  color: var(--color-text-muted);
}
.kanban-column__count.is-wip-exceeded {
  color: var(--color-status-error);
}
.kanban-column__add {
  align-self: flex-start;
}
.kanban-column__cards {
  display: flex;
  flex-direction: column;
  gap: var(--spacing-xs);
  min-height: 72px;
}
.kanban-card {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 10px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-bg-default);
}
.kanban-card:focus-visible {
  outline: 2px solid var(--color-focus-ring);
  outline-offset: 1px;
}
.kanban-card.is-dragging {
  opacity: 0.6;
}
.kanban-card.is-closed {
  opacity: 0.8;
}
.kanban-card__top {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 6px;
}
.kanban-card__title {
  font-weight: 550;
  white-space: normal;
  text-align: left;
  overflow-wrap: anywhere;
}
.kanban-card__title :deep(.n-button__content) {
  white-space: normal;
  text-align: left;
  gap: 6px;
  align-items: flex-start;
}
.kanban-card__meta {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: 4px 8px;
  font-size: var(--text-xs);
  color: var(--color-text-muted);
}
.kanban-card__due {
  display: inline-flex;
  align-items: center;
  gap: 4px;
}
.kanban-card__project {
  overflow-wrap: anywhere;
}
.kanban-card__footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
}
.kanban-card__assignee {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  min-width: 0;
  font-size: var(--text-xs);
}
.kanban-card__assignee span {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.kanban-move-menu {
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding-top: 8px;
  border-top: 1px solid var(--color-border);
}
.kanban-move-menu__field {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: var(--text-xs);
  color: var(--color-text-muted);
}
.kanban-move-menu__control {
  width: 100%;
  min-height: 32px;
  padding: 4px 8px;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-sm, 6px);
  background: var(--color-bg-default);
  color: var(--color-text);
  font: inherit;
}
.kanban-move-menu__preview {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;
  font-size: var(--text-xs);
  color: var(--color-text-muted);
}
.kanban-move-menu__actions {
  display: flex;
  align-items: center;
  gap: var(--spacing-xs);
}
.kanban-column__empty {
  padding: 16px 8px;
  border: 1px dashed var(--color-border);
  border-radius: var(--radius-sm, 6px);
  text-align: center;
  font-size: var(--text-xs);
  color: var(--color-text-muted);
}
.late {
  color: var(--color-status-error);
}
@media (max-width: 767px) {
  .kanban-mobile-switcher {
    display: flex;
  }
  .kanban-columns {
    overflow-x: visible;
  }
  .kanban-column {
    display: none;
    flex: 1 1 100%;
    min-width: 0;
  }
  .kanban-column.is-mobile-active {
    display: flex;
  }
}
</style>
