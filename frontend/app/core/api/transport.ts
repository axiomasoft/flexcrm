import type { CellCall } from './cellTransport'
import type {
  AccountsResponse,
  ForgotPasswordRequest,
  LoginRequest,
  LoginResponse,
  MeResponse,
  RegisterRequest,
  SwitchAccountResponse,
  SwitchRoleResponse,
  TwoFactorChallengeRequest,
  VerifyEmailRequest,
} from '~/core/contracts/auth.contracts'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'
import type {
  StorefrontCart,
  StorefrontCatalog,
  StorefrontOrder,
  StorefrontQuote,
} from '~/core/contracts/storefront.contracts'

export interface ApiContextHeaders {
  readonly companyId: string | null
  readonly activeRoleId: string | null
  readonly signal?: AbortSignal
  readonly idempotencyKey?: string
}

export interface ApiTransport {
  readonly mode: 'live' | 'mock'
  readonly call?: CellCall
  readonly storefront?: {
    catalog(): Promise<StorefrontCatalog>
    preview(cart: StorefrontCart): Promise<StorefrontQuote>
    place(cart: StorefrontCart, key: string): Promise<StorefrontOrder>
    history(): Promise<{ orders: StorefrontOrder[] }>
  }
  login(payload: LoginRequest): Promise<LoginResponse>
  verifyTwoFactor(payload: TwoFactorChallengeRequest): Promise<LoginResponse>
  forgotPassword(payload: ForgotPasswordRequest): Promise<{ status: string }>
  register(payload: RegisterRequest): Promise<{ status: 'accepted' }>
  verifyEmail(payload: VerifyEmailRequest): Promise<{ status: 'email_verified' }>
  fetchMe(context?: ApiContextHeaders): Promise<MeResponse>
  fetchAccounts(): Promise<AccountsResponse>
  switchAccount(accountId: string, companyId?: string | null): Promise<SwitchAccountResponse>
  switchRole(
    companyId: string,
    roleId: string,
    context?: ApiContextHeaders,
  ): Promise<SwitchRoleResponse>
  fetchShellBootstrap(context?: ApiContextHeaders): Promise<ShellBootstrap>
  workspace?(
    context: ApiContextHeaders,
    action: string,
    data?: unknown,
    signal?: AbortSignal,
  ): Promise<unknown>
  logout(): Promise<void>
}
