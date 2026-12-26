import type { F1InvoiceOpenTarget } from '~/core/navigation/verticals'
import { F1_FORBIDDEN_COMMAND_NAMES, type F1ReadTransportPort } from './f1HostContract'

export const F1_ALLOWED_LIST_FALLBACK_ROUTE = '/sales/deals' as const

export const F1_ALLOWED_READ_OPERATIONS = [
  'invoice.view',
  'invoice.list',
  'invoice.screen',
  'invoice.grid_window',
  'invoice.form_preview',
] as const

export type F1AllowedReadOperation = (typeof F1_ALLOWED_READ_OPERATIONS)[number]

const ALLOWED_OPERATION_SET: ReadonlySet<string> = new Set(F1_ALLOWED_READ_OPERATIONS)

const FORBIDDEN_REQUEST_KEYS: ReadonlySet<string> = new Set([
  'command',
  'commands',
  'pluginaction',
  'plugin_action',
  'extension',
  'extensionaction',
  'extension_action',
  'edit',
  'mutation',
  'mutations',
  'patch',
  'changes',
  'draft',
  'draftid',
  'action',
  'op',
  'operations',
  'manualmemo',
  'ledger.manual_memo',
  '__proto__',
  'constructor',
  'prototype',
])

const CALL_ID_RE = /^[A-Za-z0-9._:-]{1,128}$/
const UUIDV7_RE = /^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/
const INVOICE_ID_RE = /^[A-Za-z0-9_-]{1,128}$/

export interface F1OrdinaryReadRequest {
  readonly callId: string
  readonly generation: number
  readonly scopeKey: string
  readonly receiver: 'form' | string
  readonly operation: F1AllowedReadOperation | string
  readonly target?: F1InvoiceOpenTarget | null
  readonly dealUuid?: string
  readonly cursor?: string
  readonly limit?: number
  readonly fields?: readonly string[]
}

export type F1ReadRejectReason =
  | 'command_forbidden'
  | 'plugin_action_forbidden'
  | 'receiver_forbidden'
  | 'unknown_operation'
  | 'invalid_request'
  | 'scope_mismatch'
  | 'generation_mismatch'
  | 'duplicate_call_id'

export type F1OrdinaryReadResponse =
  | {
      readonly status: 'ok'
      readonly callId: string
      readonly generation: number
      readonly receiver: 'form'
      readonly operation: F1AllowedReadOperation
      readonly data: unknown
    }
  | {
      readonly status: 'rejected'
      readonly callId: string
      readonly generation: number
      readonly receiver: 'form'
      readonly reason: F1ReadRejectReason
      readonly message: string
    }
  | {
      readonly status: 'receiver_unavailable'
      readonly callId: string
      readonly generation: number
      readonly receiver: 'form'
      readonly fallbackRoute: typeof F1_ALLOWED_LIST_FALLBACK_ROUTE
      readonly message: string
    }
  | {
      readonly status: 'cancelled'
      readonly callId: string
      readonly generation: number
      readonly receiver: 'form'
      readonly message: string
    }
  | {
      readonly status: 'error'
      readonly callId: string
      readonly generation: number
      readonly receiver: 'form'
      readonly code: string
      readonly httpStatus?: number
      readonly message: string
    }

export type F1ReadActionHandler = (
  request: F1OrdinaryReadRequest & {
    readonly receiver: 'form'
    readonly operation: F1AllowedReadOperation
  },
  signal: AbortSignal,
) => Promise<unknown>

export interface F1ReadRegistrationOptions {
  readonly scopeKey: string
  readonly generation: number
}

export interface F1ReadDispatchOptions {
  readonly signal?: AbortSignal
  readonly onDeliver?: (response: F1OrdinaryReadResponse) => void
  readonly onReceiverUnavailable?: (response: Extract<F1OrdinaryReadResponse, { status: 'receiver_unavailable' }>) => void
}

export interface F1ReadActionHost {
  register(handler: F1ReadActionHandler, options: F1ReadRegistrationOptions): () => void
  disconnect(reason?: string): void
  hasActiveReceiver(): boolean
  activeReceiverCount(): number
  pendingCallCount(): number
  dispatch(
    request: F1OrdinaryReadRequest,
    options?: F1ReadDispatchOptions,
  ): Promise<F1OrdinaryReadResponse | null>
}

interface ActiveRegistration {
  readonly token: symbol
  readonly handler: F1ReadActionHandler
  readonly scopeKey: string
  readonly generation: number
  readonly pendingControllers: Map<string, AbortController>
  readonly unavailableNotifiers: Map<
    string,
    (response: Extract<F1OrdinaryReadResponse, { status: 'receiver_unavailable' }>) => void
  >
  active: boolean
}

function containsForbiddenKey(raw: unknown, seen = new Set<object>()): string | null {
  if (!raw || typeof raw !== 'object') return null
  if (seen.has(raw)) return null
  seen.add(raw)
  for (const key of Object.keys(raw as Record<string, unknown>)) {
    const lower = key.toLowerCase()
    if (FORBIDDEN_REQUEST_KEYS.has(lower)) {
      return key
    }
    const child = (raw as Record<string, unknown>)[key]
    if (child && typeof child === 'object') {
      const nested = containsForbiddenKey(child, seen)
      if (nested) return nested
    }
  }
  return null
}

function validateRequestShape(
  request: F1OrdinaryReadRequest,
): { readonly ok: true; readonly operation: F1AllowedReadOperation } | {
  readonly ok: false
  readonly reason: F1ReadRejectReason
  readonly message: string
} {
  if (!request || typeof request !== 'object') {
    return { ok: false, reason: 'invalid_request', message: 'Некорректный запрос чтения.' }
  }

  const callId = typeof request.callId === 'string' ? request.callId.trim() : ''
  if (!callId || !CALL_ID_RE.test(callId)) {
    return { ok: false, reason: 'invalid_request', message: 'Требуется корректный идентификатор вызова callId.' }
  }

  if (!Number.isSafeInteger(request.generation) || request.generation < 1) {
    return { ok: false, reason: 'generation_mismatch', message: 'Некорректное поколение контекста вызова.' }
  }

  if (typeof request.scopeKey !== 'string' || !request.scopeKey.trim()) {
    return { ok: false, reason: 'scope_mismatch', message: 'Требуется проверенная область scopeKey.' }
  }

  // Strictly block extension / pluginAction receivers and any non-form dispatch.
  if (request.receiver === 'pluginAction' || request.receiver === 'plugin_action') {
    return {
      ok: false,
      reason: 'plugin_action_forbidden',
      message: 'Переход к pluginAction запрещён для обычного чтения F1.',
    }
  }
  if (request.receiver !== 'form') {
    return {
      ok: false,
      reason: 'receiver_forbidden',
      message: 'Обычное чтение F1 принимает только единственный получатель "form".',
    }
  }

  const forbiddenKey = containsForbiddenKey(request)
  if (forbiddenKey !== null) {
    const lower = forbiddenKey.toLowerCase()
    const isPlugin = lower.includes('plugin') || lower.includes('extension')
    return {
      ok: false,
      reason: isPlugin ? 'plugin_action_forbidden' : 'command_forbidden',
      message: `Поле "${forbiddenKey}" запрещено в запросе чтения F1.`,
    }
  }

  const op = typeof request.operation === 'string' ? request.operation.trim() : ''
  if (!op) {
    return { ok: false, reason: 'unknown_operation', message: 'Не указана операция чтения.' }
  }
  if (F1_FORBIDDEN_COMMAND_NAMES.has(op)) {
    return {
      ok: false,
      reason: 'command_forbidden',
      message: `Команда "${op}" запрещена в профиле только чтения F1.`,
    }
  }
  if (op === 'pluginAction' || op.startsWith('plugin.') || op.startsWith('extension.')) {
    return {
      ok: false,
      reason: 'plugin_action_forbidden',
      message: `Вызов расширения "${op}" запрещён для обычного чтения F1.`,
    }
  }
  if (!ALLOWED_OPERATION_SET.has(op)) {
    return {
      ok: false,
      reason: 'unknown_operation',
      message: `Неизвестная операция чтения "${op}".`,
    }
  }

  const operation = op as F1AllowedReadOperation
  if (operation === 'invoice.view' || operation === 'invoice.form_preview') {
    const t = request.target
    if (
      !t ||
      t.kind !== 'invoice' ||
      t.version !== 'v1' ||
      !UUIDV7_RE.test(t.dealUuid) ||
      !INVOICE_ID_RE.test(t.invoiceId)
    ) {
      return {
        ok: false,
        reason: 'invalid_request',
        message: 'Для просмотра счёта требуется проверенная цель v1 (dealUuid UUIDv7 и invoiceId).',
      }
    }
  } else if (operation === 'invoice.list' || operation === 'invoice.grid_window') {
    const dealUuid = request.dealUuid ?? request.target?.dealUuid ?? ''
    if (!UUIDV7_RE.test(dealUuid)) {
      return {
        ok: false,
        reason: 'invalid_request',
        message: 'Для списка счетов требуется корректный dealUuid (UUIDv7).',
      }
    }
    if (request.limit !== undefined && (!Number.isInteger(request.limit) || request.limit < 1 || request.limit > 50)) {
      return {
        ok: false,
        reason: 'invalid_request',
        message: 'Параметр limit должен быть в диапазоне 1..50.',
      }
    }
  }

  return { ok: true, operation }
}

/**
 * Creates a single-receiver ordinary-form read-action host (`C28`, `Z273`).
 * Guarantees:
 * - At most 1 active receiver registered at any moment (`activeReceiverCount() <= 1`).
 * - Strictly binds `callId`, `generation`, and `scopeKey`.
 * - Rejects commands, unknown operations, and `pluginAction` / extension transitions.
 * - Disconnect/unmount cancels pending waits and prevents any late delivery (`onDeliver` called 0 times).
 */
export function createF1ReadActionHost(): F1ReadActionHost {
  let current: ActiveRegistration | null = null

  function detach(reg: ActiveRegistration, reason = 'Получатель чтения отключён. Возврат к списку.'): void {
    if (!reg.active) return
    reg.active = false
    if (current && current.token === reg.token) {
      current = null
    }
    const callIds = [...reg.pendingControllers.keys()]
    for (const callId of callIds) {
      const controller = reg.pendingControllers.get(callId)
      const notify = reg.unavailableNotifiers.get(callId)
      reg.pendingControllers.delete(callId)
      reg.unavailableNotifiers.delete(callId)
      controller?.abort()
      notify?.(
        Object.freeze({
          status: 'receiver_unavailable' as const,
          callId,
          generation: reg.generation,
          receiver: 'form' as const,
          fallbackRoute: F1_ALLOWED_LIST_FALLBACK_ROUTE,
          message: reason,
        }),
      )
    }
  }

  return {
    register(handler, options) {
      if (current) {
        detach(current, 'Получатель чтения заменён новым экземпляром.')
      }
      const reg: ActiveRegistration = {
        token: Symbol('f1-read-receiver'),
        handler,
        scopeKey: options.scopeKey,
        generation: options.generation,
        pendingControllers: new Map(),
        unavailableNotifiers: new Map(),
        active: true,
      }
      current = reg
      return () => {
        if (reg.active) {
          detach(reg)
        }
      }
    },

    disconnect(reason) {
      if (current) {
        detach(current, reason)
      }
    },

    hasActiveReceiver() {
      return current !== null && current.active
    },

    activeReceiverCount() {
      return current !== null && current.active ? 1 : 0
    },

    pendingCallCount() {
      return current !== null && current.active ? current.pendingControllers.size : 0
    },

    async dispatch(request, options = {}) {
      const safeCallId = typeof request?.callId === 'string' ? request.callId.trim() : ''
      const safeGen = Number.isSafeInteger(request?.generation) ? request.generation : 0
      const check = validateRequestShape(request)
      if (!check.ok) {
        const rejected: F1OrdinaryReadResponse = Object.freeze({
          status: 'rejected',
          callId: safeCallId,
          generation: safeGen,
          receiver: 'form',
          reason: check.reason,
          message: check.message,
        })
        if (!options.signal?.aborted) {
          options.onDeliver?.(rejected)
        }
        return rejected
      }

      const reg = current
      if (!reg || !reg.active) {
        const unavailable = Object.freeze({
          status: 'receiver_unavailable' as const,
          callId: safeCallId,
          generation: safeGen,
          receiver: 'form' as const,
          fallbackRoute: F1_ALLOWED_LIST_FALLBACK_ROUTE,
          message: 'Получатель обычного чтения недоступен. Возврат к разрешённому списку.',
        })
        options.onReceiverUnavailable?.(unavailable)
        if (!options.signal?.aborted) {
          options.onDeliver?.(unavailable)
        }
        return unavailable
      }

      if (reg.scopeKey !== request.scopeKey) {
        const rejected: F1OrdinaryReadResponse = Object.freeze({
          status: 'rejected',
          callId: safeCallId,
          generation: safeGen,
          receiver: 'form',
          reason: 'scope_mismatch',
          message: 'Область запроса не совпадает с активной областью получателя.',
        })
        if (!options.signal?.aborted) {
          options.onDeliver?.(rejected)
        }
        return rejected
      }

      if (reg.generation !== request.generation) {
        const rejected: F1OrdinaryReadResponse = Object.freeze({
          status: 'rejected',
          callId: safeCallId,
          generation: safeGen,
          receiver: 'form',
          reason: 'generation_mismatch',
          message: 'Поколение запроса устарело и не совпадает с активным контекстом.',
        })
        if (!options.signal?.aborted) {
          options.onDeliver?.(rejected)
        }
        return rejected
      }

      if (reg.pendingControllers.has(safeCallId)) {
        const rejected: F1OrdinaryReadResponse = Object.freeze({
          status: 'rejected',
          callId: safeCallId,
          generation: safeGen,
          receiver: 'form',
          reason: 'duplicate_call_id',
          message: 'Запрос с таким идентификатором callId уже выполняется.',
        })
        if (!options.signal?.aborted) {
          options.onDeliver?.(rejected)
        }
        return rejected
      }

      if (options.signal?.aborted) {
        return Object.freeze({
          status: 'cancelled',
          callId: safeCallId,
          generation: safeGen,
          receiver: 'form',
          message: 'Запрос отменён инициатором до отправки.',
        })
      }

      const callController = new AbortController()
      const onExternalAbort = () => callController.abort()
      options.signal?.addEventListener('abort', onExternalAbort, { once: true })

      reg.pendingControllers.set(safeCallId, callController)
      if (options.onReceiverUnavailable) {
        reg.unavailableNotifiers.set(safeCallId, options.onReceiverUnavailable)
      }

      try {
        const data = await reg.handler(
          {
            ...request,
            callId: safeCallId,
            receiver: 'form',
            operation: check.operation,
          },
          callController.signal,
        )

        // Drop response completely if initiator aborted, receiver detached, replaced, or scope/generation drifted.
        if (options.signal?.aborted) {
          return null
        }
        if (!reg.active || current?.token !== reg.token || callController.signal.aborted) {
          return Object.freeze({
            status: 'receiver_unavailable',
            callId: safeCallId,
            generation: safeGen,
            receiver: 'form',
            fallbackRoute: F1_ALLOWED_LIST_FALLBACK_ROUTE,
            message: 'Получатель отключён до получения ответа. Возврат к разрешённому списку.',
          })
        }

        const okResponse: F1OrdinaryReadResponse = Object.freeze({
          status: 'ok',
          callId: safeCallId,
          generation: safeGen,
          receiver: 'form',
          operation: check.operation,
          data,
        })
        options.onDeliver?.(okResponse)
        return okResponse
      } catch (err) {
        if (options.signal?.aborted) {
          return null
        }
        if (!reg.active || current?.token !== reg.token || callController.signal.aborted) {
          return Object.freeze({
            status: 'receiver_unavailable',
            callId: safeCallId,
            generation: safeGen,
            receiver: 'form',
            fallbackRoute: F1_ALLOWED_LIST_FALLBACK_ROUTE,
            message: 'Получатель отключён во время ожидания ответа. Возврат к разрешённому списку.',
          })
        }

        const typedErr = err as { code?: unknown; status?: unknown; message?: unknown } | null
        const code = typeof typedErr?.code === 'string' && typedErr.code ? typedErr.code : 'f1_read_failed'
        const httpStatus = typeof typedErr?.status === 'number' ? typedErr.status : undefined
        const message =
          typeof typedErr?.message === 'string' && typedErr.message
            ? typedErr.message
            : 'Не удалось выполнить чтение данных.'

        const errorResponse: F1OrdinaryReadResponse = Object.freeze({
          status: 'error',
          callId: safeCallId,
          generation: safeGen,
          receiver: 'form',
          code,
          httpStatus,
          message,
        })
        options.onDeliver?.(errorResponse)
        return errorResponse
      } finally {
        options.signal?.removeEventListener('abort', onExternalAbort)
        reg.pendingControllers.delete(safeCallId)
        reg.unavailableNotifiers.delete(safeCallId)
      }
    },
  }
}

/**
 * Binds the ordinary-form receiver strictly to the read-only F1 transport port.
 * Zero commands, zero edits, zero extension delegation.
 */
export function createTransportBackedReadHandler(transport: F1ReadTransportPort): F1ReadActionHandler {
  return (request, signal) => {
    switch (request.operation) {
      case 'invoice.screen':
        return transport.getInvoiceScreen({ version: 'aifina.ui/v2' }, signal)
      case 'invoice.list':
        return transport.listInvoices(
          {
            dealUuid: request.dealUuid ?? request.target?.dealUuid ?? '',
            version: 'v1',
            cursor: request.cursor,
            limit: request.limit,
          },
          signal,
        )
      case 'invoice.view':
        return transport.getInvoice(
          {
            dealUuid: request.target!.dealUuid,
            invoiceId: request.target!.invoiceId,
            version: 'v1',
            revision: request.target!.revision,
            snapshot: request.target!.snapshot,
          },
          signal,
        )
      case 'invoice.grid_window':
        return transport.gridWindow(
          {
            dealUuid: request.dealUuid ?? request.target?.dealUuid ?? '',
            version: 'v1',
            snapshot: request.target?.snapshot,
            cursor: request.cursor,
            limit: request.limit,
          },
          signal,
        )
      case 'invoice.form_preview':
        return transport.formPreview(
          {
            dealUuid: request.target!.dealUuid,
            invoiceId: request.target!.invoiceId,
            version: 'v1',
            snapshot: request.target!.snapshot,
            revision: request.target!.revision,
            fields: request.fields,
          },
          signal,
        )
    }
  }
}

export const defaultF1ReadActionHost: F1ReadActionHost = createF1ReadActionHost()
