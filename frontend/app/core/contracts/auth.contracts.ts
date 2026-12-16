import * as v from 'valibot'

export const AccountSummarySchema = v.object({
  account_id: v.string(),
  slug: v.string(),
  display_name: v.string(),
  status: v.optional(v.string(), 'active'),
  last_company_id: v.nullable(v.string()),
})

export type AccountSummary = v.InferOutput<typeof AccountSummarySchema>

export const LoginRequestSchema = v.object({
  email: v.pipe(v.string(), v.email('Введите корректный email')),
  password: v.pipe(v.string(), v.minLength(1, 'Введите пароль')),
  device_name: v.string(),
})

export type LoginRequest = v.InferOutput<typeof LoginRequestSchema>

export const LoginTwoFactorChallengeSchema = v.object({
  two_factor: v.literal(true),
})

export const LoginSuccessSchema = v.object({
  two_factor: v.optional(v.literal(false)),
  identity_id: v.string(),
  refresh_token: v.optional(v.string()),
  accounts: v.array(AccountSummarySchema),
})

export const LoginResponseSchema = v.union([LoginTwoFactorChallengeSchema, LoginSuccessSchema])
export type LoginResponse = v.InferOutput<typeof LoginResponseSchema>

export const TwoFactorChallengeRequestSchema = v.union([
  v.object({ code: v.pipe(v.string(), v.regex(/^\d{6}$/, 'Код состоит из 6 цифр')) }),
  v.object({ recovery_code: v.pipe(v.string(), v.minLength(16, 'Введите резервный код')) }),
])
export type TwoFactorChallengeRequest = v.InferOutput<typeof TwoFactorChallengeRequestSchema>

export const ForgotPasswordRequestSchema = v.object({
  email: v.pipe(v.string(), v.email('Введите корректный email')),
})
export type ForgotPasswordRequest = v.InferOutput<typeof ForgotPasswordRequestSchema>

export const RegisterRequestSchema = v.object({
  email: v.pipe(v.string(), v.trim(), v.email('Введите корректный email'), v.maxLength(254, 'Слишком длинный email')),
})
export type RegisterRequest = v.InferOutput<typeof RegisterRequestSchema>

export const RegistrationTokenSchema = v.pipe(
  v.string(),
  v.regex(/^[a-f0-9]{64}$/, 'Ссылка для регистрации недействительна. Запросите новую.'),
)
export const VerifyEmailRequestSchema = v.pipe(
  v.object({
    token: RegistrationTokenSchema,
    full_name: v.pipe(v.string(), v.trim(), v.minLength(1, 'Введите имя'), v.maxLength(200, 'Имя должно быть не длиннее 200 символов')),
    password: v.pipe(v.string(), v.minLength(12, 'Введите не менее 12 символов'), v.maxLength(1024, 'Пароль слишком длинный')),
    password_confirmation: v.string(),
  }),
  v.check((input) => input.password === input.password_confirmation, 'Пароли не совпадают'),
)
export type VerifyEmailRequest = v.InferOutput<typeof VerifyEmailRequestSchema>

export const AccountsResponseSchema = v.object({
  accounts: v.array(AccountSummarySchema),
})
export type AccountsResponse = v.InferOutput<typeof AccountsResponseSchema>

export const MeResponseSchema = v.object({
  identity: v.optional(
    v.object({
      id: v.string(),
      email: v.string(),
      full_name: v.string(),
      avatar_url: v.nullish(v.string()),
      locale: v.optional(v.string(), 'ru-RU'),
      timezone: v.optional(v.string(), 'Europe/Moscow'),
      profile_version: v.optional(v.number(), 1),
    }),
  ),
  identity_id: v.optional(v.string()),
  full_name: v.optional(v.string()),
  email: v.optional(v.string()),
  account_id: v.nullable(v.string()),
  company_id: v.nullable(v.string()),
  company_mode: v.optional(v.string(), 'single'),
  locale: v.optional(v.nullable(v.string()), 'ru-RU'),
  timezone: v.optional(v.nullable(v.string()), 'Europe/Moscow'),
  active_role_id: v.nullable(v.string()),
  session_epoch: v.optional(v.nullable(v.number()), 1),
})
export type MeResponse = v.InferOutput<typeof MeResponseSchema>

export const SwitchAccountResponseSchema = v.object({
  account_id: v.string(),
  company_id: v.nullable(v.string()),
  expires_in: v.number(),
  assertion: v.optional(v.string()),
  replay_until: v.optional(v.union([v.number(), v.string()])),
})
export type SwitchAccountResponse = v.InferOutput<typeof SwitchAccountResponseSchema>

export const SwitchRoleResponseSchema = v.object({
  company_id: v.string(),
  active_role_id: v.string(),
  role_code: v.string(),
  role_revision: v.number(),
  session_epoch: v.number(),
  company_mode: v.optional(v.string(), 'single'),
  ui_capabilities_hash: v.string(),
})
export type SwitchRoleResponse = v.InferOutput<typeof SwitchRoleResponseSchema>

export interface NormalizedIdentity {
  readonly id: string
  readonly email: string
  readonly fullName: string
  readonly avatarUrl: string | null
  readonly locale: string
  readonly timezone: string
}

export function normalizeMeIdentity(me: MeResponse): NormalizedIdentity {
  if (me.identity) {
    return {
      id: me.identity.id,
      email: me.identity.email,
      fullName: me.identity.full_name,
      avatarUrl: me.identity.avatar_url ?? null,
      locale: me.identity.locale,
      timezone: me.identity.timezone,
    }
  }
  return {
    id: me.identity_id ?? 'unknown',
    email: me.email ?? '',
    fullName: me.full_name ?? me.email ?? 'Пользователь',
    avatarUrl: null,
    locale: me.locale ?? 'ru-RU',
    timezone: me.timezone ?? 'Europe/Moscow',
  }
}
