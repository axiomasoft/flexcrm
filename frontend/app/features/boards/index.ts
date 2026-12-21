export { default as BoardView } from './BoardView.vue'
export const loadBoardView = () => import('./BoardView.vue')
export {
  buildMoveCommandPayload,
  captureMoveSnapshot,
  createBoardDropAdapter,
  restoreMoveSnapshot,
  type BoardCardItem,
  type BoardColumnItem,
  type BoardDropAdapterOptions,
  type BoardMoveCommandPayload,
  type BoardMoveSnapshot,
  type MoveInputMethod,
} from './dropAdapter'
