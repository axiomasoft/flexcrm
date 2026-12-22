import { ApiError } from '~/core/contracts/problem.contracts'

export const RESEND_COOLDOWN_SECONDS = 60
export const REGISTRATION_PENDING_STORAGE_KEY = 'flexcrm:registration:pending'
export const REGISTRATION_PENDING_TTL_MS = 30 * 60 * 1000

export type RegistrationErrorKind =
  | 'validation'
  | 'conflict'
  | 'rate_limit'
  | 'unavailable'
  | 'network'
  | 'invalid_token'
  | 'unknown'

export interface RegistrationErrorResult {
  readonly kind: RegistrationErrorKind
  readonly message: string
}

export interface PendingRegistrationState {
  readonly email: string
  readonly sentAt: number
  readonly resendUntil: number
}

export function maskEmail(raw: string): string {
  const trimmed = raw.trim()
  const atIndex = trimmed.lastIndexOf('@')
  if (atIndex <= 0 || atIndex === trimmed.length - 1) return '***'
  const local = trimmed.slice(0, atIndex)
  const domain = trimmed.slice(atIndex + 1)
  if (local.length === 1) return `*@${domain}`
  if (local.length === 2) return `${local[0]}*@${domain}`
  if (local.length === 3) return `${local[0]}*${local[2]}@${domain}`
  return `${local[0]}***${local[local.length - 1]}@${domain}`
}

export function classifyRegistrationError(
  failure: unknown,
  mode: 'mock' | 'live',
  verify: boolean,
): RegistrationErrorResult {
  const mockMessage = verify
    ? 'В деморежиме подтверждение почты недоступно.'
    : 'В деморежиме регистрация и отправка писем недоступны.'

  if (failure instanceof ApiError) {
    if (failure.errorCode.endsWith('registration_token_invalid')) {
      return {
        kind: 'invalid_token',
        message: 'Ссылка недействительна, устарела или уже использована.',
      }
    }
    if (failure.status === 409) {
      return {
        kind: 'conflict',
        message: 'Аккаунт с таким адресом уже существует. Войдите или восстановите пароль.',
      }
    }
    if (failure.status === 422) {
      const firstFieldError = Object.values(failure.fieldErrors).flat().find(Boolean)
      const detail =
        failure.detail &&
        failure.detail !== 'Ошибка запроса' &&
        failure.detail !== 'Не удалось выполнить запрос.'
          ? failure.detail
          : ''
      return {
        kind: 'validation',
        message:
          firstFieldError ||
          detail ||
          'Проверьте корректность введённых данных и попробуйте ещё раз.',
      }
    }
    if (failure.status === 429) {
      return {
        kind: 'rate_limit',
        message: 'Слишком много попыток. Попробуйте позже.',
      }
    }
    if (failure.status === 503) {
      return {
        kind: 'unavailable',
        message:
          mode === 'mock'
            ? mockMessage
            : 'Сервис временно недоступен. Ваши данные сохранены — попробуйте ещё раз позже.',
      }
    }
    if (mode === 'mock') {
      return { kind: 'unavailable', message: mockMessage }
    }
    return {
      kind: 'unknown',
      message: 'Не удалось завершить запрос. Проверьте данные и попробуйте ещё раз.',
    }
  }

  if (
    failure instanceof TypeError ||
    (failure instanceof Error && /network|fetch|offline/i.test(failure.message))
  ) {
    return {
      kind: 'network',
      message: 'Нет связи с сервером. Проверьте подключение к интернету и попробуйте ещё раз.',
    }
  }

  if (mode === 'mock') {
    return { kind: 'unavailable', message: mockMessage }
  }

  return {
    kind: 'unknown',
    message: 'Не удалось завершить запрос. Попробуйте ещё раз.',
  }
}

export function readPendingRegistration(now = Date.now()): PendingRegistrationState | null {
  if (typeof window === 'undefined') return null
  try {
    const raw = window.sessionStorage.getItem(REGISTRATION_PENDING_STORAGE_KEY)
    if (!raw) return null
    const parsed = JSON.parse(raw) as Partial<PendingRegistrationState> | null
    if (
      !parsed ||
      typeof parsed.email !== 'string' ||
      !parsed.email.includes('@') ||
      typeof parsed.sentAt !== 'number' ||
      !Number.isFinite(parsed.sentAt) ||
      typeof parsed.resendUntil !== 'number' ||
      !Number.isFinite(parsed.resendUntil)
    ) {
      clearPendingRegistration()
      return null
    }
    if (now - parsed.sentAt >= REGISTRATION_PENDING_TTL_MS || parsed.sentAt > now + 60_000) {
      clearPendingRegistration()
      return null
    }
    return {
      email: parsed.email,
      sentAt: parsed.sentAt,
      resendUntil: parsed.resendUntil,
    }
  } catch {
    clearPendingRegistration()
    return null
  }
}

export function writePendingRegistration(state: PendingRegistrationState): void {
  if (typeof window === 'undefined') return
  try {
    window.sessionStorage.setItem(REGISTRATION_PENDING_STORAGE_KEY, JSON.stringify(state))
  } catch {
    // Ignore storage quota or privacy-mode errors.
  }
}

export function clearPendingRegistration(): void {
  if (typeof window === 'undefined') return
  try {
    window.sessionStorage.removeItem(REGISTRATION_PENDING_STORAGE_KEY)
  } catch {
    // Ignore storage errors.
  }
}
