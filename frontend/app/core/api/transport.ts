import type {
  AccountsResponse,
  ForgotPasswordRequest,
  LoginRequest,
  LoginResponse,
  MeResponse,
  SwitchAccountResponse,
  SwitchRoleResponse,
  TwoFactorChallengeRequest,
} from '~/core/contracts/auth.contracts'
import type { ShellBootstrap } from '~/core/contracts/shell.contracts'

export interface ApiContextHeaders {
  readonly companyId: string | null
  readonly activeRoleId: string | null
}

export interface ApiTransport {
  readonly mode: 'live' | 'mock'
  login(payload: LoginRequest): Promise<LoginResponse>
  verifyTwoFactor(payload: TwoFactorChallengeRequest): Promise<LoginResponse>
  forgotPassword(payload: ForgotPasswordRequest): Promise<{ status: string }>
  fetchMe(context?: ApiContextHeaders): Promise<MeResponse>
  fetchAccounts(): Promise<AccountsResponse>
  switchAccount(accountId: string, companyId?: string | null): Promise<SwitchAccountResponse>
  switchRole(
    companyId: string,
    roleId: string,
    context?: ApiContextHeaders,
  ): Promise<SwitchRoleResponse>
  fetchShellBootstrap(context?: ApiContextHeaders): Promise<ShellBootstrap>
  workspace?(context: ApiContextHeaders, action: string, data?: unknown): Promise<unknown>
  logout(): Promise<void>
}
