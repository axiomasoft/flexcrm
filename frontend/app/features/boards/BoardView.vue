<script setup lang="ts">
import { computed, nextTick, ref } from 'vue'
import FxAlert from '~/components/ui/FxAlert.vue'
import FxButton from '~/components/ui/FxButton.vue'
import {
  buildMoveCommandPayload,
  captureMoveSnapshot,
  createBoardDropAdapter,
  restoreMoveSnapshot,
  type BoardCardItem,
  type BoardColumnItem,
  type BoardMoveCommandPayload,
  type MoveInputMethod,
} from './dropAdapter'

const props = withDefaults(
  defineProps<{
    boardId: string
    columns: readonly BoardColumnItem[]
    cards: readonly BoardCardItem[]
    gestureEnabled?: boolean
    onMoveCard?: (payload: BoardMoveCommandPayload) => Promise<void>
    onReloadBoard?: () => Promise<void>
  }>(),
  {
    gestureEnabled: true,
    onMoveCard: undefined,
    onReloadBoard: undefined,
  },
)

const boardRoot = ref<HTMLElement | null>(null)
const busy = ref(false)
const conflictMessage = ref<string | null>(null)
const menuCardId = ref<string | null>(null)
const selectedColumnId = ref<string>('')
const selectedPosition = ref<number>(0)

const cardsByColumn = computed(() => {
  const map = new Map<string, BoardCardItem[]>()
  for (const col of props.columns) {
    map.set(col.column_id, [])
  }
  for (const card of props.cards) {
    const list = map.get(card.column_id)
    if (list) list.push(card)
  }
  return map
})

async function handleMove(
  cardId: string,
  targetColumnId: string,
  targetIndex: number,
  _method: MoveInputMethod,
): Promise<void> {
  if (busy.value) return
  const card = props.cards.find((c) => c.entity_id === cardId)
  if (!card) return

  const sourceCards = cardsByColumn.value.get(card.column_id) ?? []
  const targetCards = cardsByColumn.value.get(targetColumnId) ?? []
  const snapshot = captureMoveSnapshot(card, sourceCards, boardRoot.value)
  const payload = buildMoveCommandPayload(props.boardId, card, targetColumnId, targetIndex, targetCards)

  busy.value = true
  conflictMessage.value = null
  try {
    if (props.onMoveCard) {
      await props.onMoveCard(payload)
    }
    menuCardId.value = null
  } catch (err: unknown) {
    conflictMessage.value = err instanceof Error
      ? err.message
      : 'Конфликт перемещения карточки. Выполняется обновление доски.'
    if (props.onReloadBoard) {
      await props.onReloadBoard()
    }
    await nextTick()
    restoreMoveSnapshot(snapshot, boardRoot.value, boardRoot.value)
  } finally {
    busy.value = false
  }
}

const adapter = createBoardDropAdapter({
  gestureEnabled: props.gestureEnabled,
  onMoveRequest: (cardId, targetColumnId, targetIndex, method) => {
    void handleMove(cardId, targetColumnId, targetIndex, method)
  },
})

function openMoveMenu(card: BoardCardItem): void {
  menuCardId.value = card.entity_id
  selectedColumnId.value = card.column_id
  selectedPosition.value = 0
}

function closeMoveMenu(): void {
  const previousCardId = menuCardId.value
  menuCardId.value = null
  if (previousCardId && boardRoot.value) {
    const trigger = boardRoot.value.querySelector<HTMLElement>(`[data-board-menu-trigger="${previousCardId}"]`)
    trigger?.focus({ preventScroll: true })
  }
}

function confirmMenuMove(cardId: string): void {
  if (!selectedColumnId.value) return
  adapter.onMenuMove(cardId, selectedColumnId.value, selectedPosition.value)
}

function onCardKeydown(card: BoardCardItem, event: KeyboardEvent): void {
  if (event.key === 'Escape' && menuCardId.value === card.entity_id) {
    event.preventDefault()
    closeMoveMenu()
    return
  }
  if (!event.altKey) return
  const colIdx = props.columns.findIndex((c) => c.column_id === card.column_id)
  if (colIdx < 0) return

  if (event.key === 'ArrowRight' && colIdx < props.columns.length - 1) {
    event.preventDefault()
    const nextCol = props.columns[colIdx + 1]
    if (nextCol) {
      const targetLen = (cardsByColumn.value.get(nextCol.column_id) ?? []).length
      adapter.onKeyboardMove(card.entity_id, nextCol.column_id, targetLen)
    }
  } else if (event.key === 'ArrowLeft' && colIdx > 0) {
    event.preventDefault()
    const prevCol = props.columns[colIdx - 1]
    if (prevCol) {
      const targetLen = (cardsByColumn.value.get(prevCol.column_id) ?? []).length
      adapter.onKeyboardMove(card.entity_id, prevCol.column_id, targetLen)
    }
  }
}
</script>

<template>
  <section ref="boardRoot" class="fx-board" aria-label="Канбан-доска">
    <FxAlert v-if="conflictMessage" type="error" role="alert">
      {{ conflictMessage }}
    </FxAlert>

    <div class="fx-board-columns" role="list">
      <article
        v-for="col in columns"
        :key="col.column_id"
        class="fx-board-column"
        role="listitem"
        :data-board-column="col.column_id"
        @dragover="adapter.onDragOver($event)"
        @drop="adapter.onDrop(col.column_id, (cardsByColumn.get(col.column_id) ?? []).length, $event)"
      >
        <header class="fx-board-column-header">
          <h2 class="fx-board-column-title">{{ col.title }}</h2>
          <span class="fx-board-column-count" :data-wip-exceeded="col.wip_limit_hard !== null && col.card_count >= col.wip_limit_hard">
            {{ col.card_count }}<template v-if="col.wip_limit_hard !== null"> / {{ col.wip_limit_hard }}</template>
          </span>
        </header>

        <div class="fx-board-cards">
          <div
            v-for="(card, idx) in cardsByColumn.get(col.column_id) ?? []"
            :key="card.entity_id"
            class="fx-board-card"
            tabindex="0"
            :draggable="gestureEnabled && !busy"
            :data-board-card="card.entity_id"
            :data-position-version="card.position_version"
            @dragstart="adapter.onDragStart(card.entity_id, $event)"
            @dragover.stop="adapter.onDragOver($event)"
            @drop.stop="adapter.onDrop(col.column_id, idx, $event)"
            @keydown="onCardKeydown(card, $event)"
          >
            <div class="fx-board-card-body">
              <span class="fx-board-card-title">{{ card.title || card.entity_id }}</span>
              <FxButton
                text
                size="small"
                :disabled="busy"
                :data-board-menu-trigger="card.entity_id"
                aria-label="Переместить карточку"
                @click="openMoveMenu(card)"
              >
                Переместить
              </FxButton>
            </div>

            <div
              v-if="menuCardId === card.entity_id"
              class="fx-board-move-menu"
              role="dialog"
              aria-label="Выбор колонки и позиции"
              @keydown.esc.stop.prevent="closeMoveMenu"
            >
              <label>
                Колонка
                <select v-model="selectedColumnId">
                  <option v-for="opt in columns" :key="opt.column_id" :value="opt.column_id">
                    {{ opt.title }}
                  </option>
                </select>
              </label>
              <label>
                Позиция
                <input v-model.number="selectedPosition" type="number" min="0" />
              </label>
              <div class="fx-board-move-menu-actions">
                <FxButton type="primary" size="small" :disabled="busy" @click="confirmMenuMove(card.entity_id)">
                  Применить
                </FxButton>
                <FxButton text size="small" @click="closeMoveMenu">Отмена</FxButton>
              </div>
            </div>
          </div>

          <div
            v-if="(cardsByColumn.get(col.column_id) ?? []).length === 0"
            class="fx-board-empty-slot"
            data-board-empty-slot="true"
          >
            Перетащите карточку сюда
          </div>
        </div>
      </article>
    </div>
  </section>
</template>

<style scoped lang="scss">
.fx-board {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.fx-board-columns {
  display: flex;
  gap: 12px;
  overflow-x: auto;
  padding-bottom: 8px;
}
.fx-board-column {
  flex: 0 0 280px;
  display: flex;
  flex-direction: column;
  gap: 8px;
  padding: 12px;
  border-radius: 8px;
  background: var(--color-surface-subtle, #f6f7f9);
}
.fx-board-column-header {
  display: flex;
  justify-content: space-between;
  align-items: center;
}
.fx-board-column-title {
  margin: 0;
  font-size: 14px;
  font-weight: 600;
}
.fx-board-cards {
  display: flex;
  flex-direction: column;
  gap: 8px;
  min-height: 64px;
}
.fx-board-card {
  padding: 10px;
  border-radius: 6px;
  background: var(--color-surface-default, #ffffff);
  box-shadow: 0 1px 2px rgba(0, 0, 0, 0.06);
}
.fx-board-card-body {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 8px;
}
.fx-board-empty-slot {
  padding: 16px 8px;
  text-align: center;
  border: 1px dashed var(--color-border-default, #d0d5dd);
  border-radius: 6px;
  font-size: 12px;
  color: var(--color-text-muted, #667085);
}
.fx-board-move-menu {
  margin-top: 8px;
  padding-top: 8px;
  border-top: 1px solid var(--color-border-default, #e4e7ec);
  display: flex;
  flex-direction: column;
  gap: 6px;
}
.fx-board-move-menu-actions {
  display: flex;
  gap: 8px;
}
</style>
