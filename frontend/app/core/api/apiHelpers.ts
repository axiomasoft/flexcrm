import { ApiError } from '~/core/contracts/problem.contracts'

export function unavailable(): ApiError {
  return new ApiError({
    status: 404,
    type: 'about:blank',
    title: 'Действие недоступно в этой рабочей области.',
    error_code: 'operation_unavailable',
  })
}

export function newIdempotencyKey(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID()
  }
  return `fx-${Date.now()}-${Math.random().toString(16).slice(2)}`
}
