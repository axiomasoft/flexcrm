<?php

declare(strict_types=1);

namespace FlexCrm\Modules\VerticalHost\Infrastructure\Federation;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use FlexChassis\Kernel\Identifiers\UuidV7;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenAction;
use FlexCrm\Modules\VerticalHost\Application\Actions\IssueSiblingLaunchTokenInput;
use FlexCrm\Modules\VerticalHost\Application\Services\SiblingSsoDelegationService;
use FlexCrm\Modules\VerticalHost\Infrastructure\Security\ParitoneSiblingConfirmationV1;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\ConnectionInterface;
use Throwable;

/**
 * Server-side sibling launch & OBO delegation adapter for F1 (`C15a`, `Z258`, `Z259`).
 *
 * Composes:
 * - C14a (`IssueSiblingLaunchTokenAction`): S09 seat pool, owner, expiry, `s6`, feature, and `aifina.ledger.read`.
 * - Single-use server-side redemption (`SiblingSsoDelegationService::redeemLaunchToken`): 60s launch -> 900s OBO.
 * - C13 (`ParitoneSiblingConfirmationV1` + `SiblingF1ReadOnlyGatewayGuard`): Message 3 verification & closed F1 routes.
 *
 * Invariants:
 * - Launch tokens, OBO access tokens, nonces, cookies, and session IDs NEVER leave the server or enter logs.
 * - OBO context is terminated immediately (even before 900s) upon any change in role, seat, expiry,
 *   assignment version, grant epoch, rev epoch, CRM policy epoch (`c4`), or Aifina policy epoch (`p7`).
 * - CRM `policy_epoch` and Aifina `aifina_policy_epoch` are tracked strictly independently (never copied).
 * - External redeem I/O is forbidden inside an open DB transaction (`S04`).
 */
final class SiblingServerLaunchAdapter
{
    private const array FORBIDDEN_PASSTHROUGH_KEYS = [
        'crm_session_token',
        'session_token',
        'session_id',
        'refresh_token',
        'cookie',
        'authorization',
    ];

    /**
     * @var array<string, array{
     *   context_handle: string,
     *   exchange_id: string,
     *   access_token: string,
     *   account_id: string,
     *   company_id: string,
     *   actor_user_id: string,
     *   active_role_id: string,
     *   installed_app_id: string,
     *   app_slug: string,
     *   placement_code: string,
     *   app_seat_allocation_id: string,
     *   seat_access_mode: string,
     *   granted_scopes: list<string>,
     *   rev_epoch: int,
     *   crm_policy_epoch: int,
     *   aifina_policy_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   assignment_version: int,
     *   app_grant_epoch: int,
     *   issued_at_unix: int,
     *   expires_at_unix: int,
     *   status: 'active'
     * }>
     */
    private array $oboContexts = [];

    /**
     * @var array<string, array{
     *   exchange_id: string,
     *   context_handle: ?string,
     *   account_id: string,
     *   company_id: string,
     *   actor_user_id: string,
     *   app_slug: string,
     *   placement_code: string,
     *   status: 'pending'|'active'|'uncertain_outcome'|'uncertain_closed'|'failed_closed'|'revoked',
     *   crm_policy_epoch: ?int,
     *   aifina_policy_epoch: ?int,
     *   role_epoch: ?int,
     *   app_seat_epoch: ?int,
     *   assignment_version: ?int,
     *   app_grant_epoch: ?int,
     *   updated_at_unix: int,
     *   reason_code: ?string
     * }>
     */
    private array $exchanges = [];

    /**
     * @param Closure(OperationContext): array{
     *   active_company_id: string,
     *   active_role_id: string,
     *   installed_app_id: string,
     *   app_seat_allocation_id: string,
     *   seat_expires_at: string,
     *   assignment_version: int,
     *   app_grant_epoch: int,
     *   rev_epoch: int,
     *   policy_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   aifina_policy_epoch: ?int
     * } $liveStateResolver
     * @param ?Closure(string, string, string, string, string): array{
     *   access_token: string,
     *   token_type: string,
     *   expires_in: int,
     *   aud: string,
     *   claims: array<string, mixed>
     * } $redeemInvoker
     * @param ?Closure(array<string, scalar|null>): void $auditLogger
     * @param ?Closure(): DateTimeImmutable $clock
     */
    public function __construct(
        private readonly IssueSiblingLaunchTokenAction $launchAction,
        private readonly SiblingSsoDelegationService $ssoService,
        private readonly Closure $liveStateResolver,
        private readonly ParitoneSiblingConfirmationV1 $confirmationCodec,
        private readonly SiblingF1ReadOnlyGatewayGuard $f1GatewayGuard,
        private readonly ?Closure $redeemInvoker = null,
        private readonly ?Closure $auditLogger = null,
        private readonly ?Closure $clock = null,
        private readonly ?ConnectionInterface $db = null,
    ) {}

    /**
     * Opens a single server-side delegated OBO context via C14a issue + atomic single-use redeem.
     * NEVER returns launch_token, access_token, nonce, or session identifiers to callers.
     *
     * @return array{
     *   context_handle: string,
     *   exchange_id: string,
     *   status: 'active',
     *   scope: array{
     *     account_id: string,
     *     company_id: string,
     *     installed_app_id: string,
     *     placement_code: string,
     *     seat_access_mode: string,
     *     granted_scopes: list<string>
     *   },
     *   versions: array{
     *     crm_policy_epoch: int,
     *     aifina_policy_epoch: int,
     *     rev_epoch: int,
     *     role_epoch: int,
     *     app_seat_epoch: int,
     *     assignment_version: int,
     *     app_grant_epoch: int
     *   },
     *   expires_at_unix: int,
     *   max_ttl_seconds: int
     * }
     */
    #[\NoDiscard]
    public function openServerContext(
        OperationContext $ctx,
        string $placementCode,
        ?string $entityRef = null,
        string $appSlug = 'aifina',
    ): array {
        $startedAt = hrtime(true);
        $exchangeId = 'sbl_ex_'.UuidV7::generate();
        $correlationId = $ctx->operationId->value;
        $now = $this->nowUtc();
        $nowUnix = $now->getTimestamp();

        $internalCtx = $this->toInternalWireContext($ctx);
        $companyId = $internalCtx->activeCompanyId !== null ? $internalCtx->activeCompanyId->value : '';
        $roleId = $internalCtx->activeRoleId !== null ? $internalCtx->activeRoleId->value : '';
        if ($companyId === '' || $roleId === '') {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'vertical_host.active_company_required',
                detail: 'Explicit active company and role are required before server-side sibling launch.',
                httpStatusOverride: 403,
            );
        }

        $this->exchanges[$exchangeId] = [
            'exchange_id' => $exchangeId,
            'context_handle' => null,
            'account_id' => $internalCtx->accountId->value,
            'company_id' => $companyId,
            'actor_user_id' => $internalCtx->actorUserId->value,
            'app_slug' => $appSlug,
            'placement_code' => $placementCode,
            'status' => 'pending',
            'crm_policy_epoch' => $internalCtx->policyEpoch,
            'aifina_policy_epoch' => null,
            'role_epoch' => null,
            'app_seat_epoch' => null,
            'assignment_version' => null,
            'app_grant_epoch' => null,
            'updated_at_unix' => $nowUnix,
            'reason_code' => null,
        ];

        try {
            // 1. C14a read-only eligibility + S09 seat pool + owner/expiry/s6/feature/permission check.
            $issued = $this->launchAction->execute(
                new IssueSiblingLaunchTokenInput(
                    appSlug: $appSlug,
                    placementCode: $placementCode,
                    entityRef: $entityRef,
                ),
                $internalCtx,
            );

            // 2. S04: strictly forbid back-channel redeem I/O inside an open database transaction.
            $this->assertOutsideDatabaseTransaction('openServerContext');

            // 3. Server-side single-use redemption of 60s launch_token -> 900s server-only OBO token.
            $redeemed = $this->redeemInvoker !== null
                ? ($this->redeemInvoker)(
                    $issued->launchToken,
                    $issued->audience,
                    $issued->nonce,
                    $internalCtx->accountId->value,
                    $correlationId,
                )
                : $this->ssoService->redeemLaunchToken(
                    launchToken: $issued->launchToken,
                    expectedAudience: $issued->audience,
                    expectedNonce: $issued->nonce,
                    expectedAccountId: $internalCtx->accountId->value,
                );
        } catch (DomainProblem $e) {
            $isUncertain = $e->httpStatus() === 502 || $e->httpStatus() === 503 || $e->httpStatus() === 504;
            $exchange = $this->exchanges[$exchangeId];
            $exchange['status'] = $isUncertain ? 'uncertain_outcome' : 'failed_closed';
            $exchange['updated_at_unix'] = $this->nowUtc()->getTimestamp();
            $exchange['reason_code'] = $e->errorCode;
            $this->exchanges[$exchangeId] = $exchange;
            if ($isUncertain) {
                $this->purgeMatchingContexts(
                    $internalCtx->accountId->value,
                    $companyId,
                    $internalCtx->actorUserId->value,
                    $appSlug,
                    'redeem_uncertain',
                );
            }
            $this->emitLog($correlationId, 'sibling.open_context', $isUncertain ? 'uncertain_outcome' : 'failed_closed', $e->errorCode, null, $internalCtx, $appSlug, $placementCode, null, $startedAt);
            throw $e;
        } catch (Throwable) {
            $exchange = $this->exchanges[$exchangeId];
            $exchange['status'] = 'uncertain_outcome';
            $exchange['updated_at_unix'] = $this->nowUtc()->getTimestamp();
            $exchange['reason_code'] = 'auth.sibling_redeem_uncertain';
            $this->exchanges[$exchangeId] = $exchange;
            $this->purgeMatchingContexts(
                $internalCtx->accountId->value,
                $companyId,
                $internalCtx->actorUserId->value,
                $appSlug,
                'redeem_uncertain',
            );
            $this->emitLog($correlationId, 'sibling.open_context', 'uncertain_outcome', 'auth.sibling_redeem_uncertain', null, $internalCtx, $appSlug, $placementCode, null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_redeem_uncertain',
                detail: 'Sibling launch redemption outcome is unknown; close stale delegation, reconcile exchange, and start a new exchange.',
                context: [
                    'exchange_id' => $exchangeId,
                    'recovery_action' => 'reconcile_and_start_new_exchange',
                ],
                httpStatusOverride: 503,
            );
        }

        // 4. Validate redeemed OBO claims strictly and confirm live versions (CRM c4 vs Aifina p7 independently).
        $claims = $redeemed['claims'];
        $this->assertZeroPassthrough($claims);

        $oboAud = $redeemed['aud'];
        $oboIat = $claims['iat'] ?? null;
        $oboExp = $claims['exp'] ?? null;
        $oboSub = (string) ($claims['sub'] ?? '');
        if (
            $oboAud !== SiblingSsoDelegationService::DEFAULT_AIFINA_AUDIENCE
            || ! is_int($oboIat)
            || ! is_int($oboExp)
            || ($oboExp - $oboIat) < 1
            || ($oboExp - $oboIat) > SiblingSsoDelegationService::OBO_ACCESS_TOKEN_TTL_SECONDS
            || $nowUnix < ($oboIat - SiblingSsoDelegationService::CLOCK_SKEW_SECONDS)
            || $nowUnix >= $oboExp
            || ! hash_equals($internalCtx->actorUserId->value, $oboSub)
        ) {
            $this->failExchangeClosed($exchangeId, 'auth.sibling_obo_claims_invalid', $correlationId, $internalCtx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_obo_claims_invalid',
                detail: 'Redeemed server OBO token failed audience, subject, or 900s window checks.',
                httpStatusOverride: 401,
            );
        }

        /** @var array<string, mixed> $flexBlock */
        $flexBlock = is_array($claims['flexcrm'] ?? null) ? $claims['flexcrm'] : [];
        /** @var array<string, mixed> $epochs */
        $epochs = is_array($flexBlock['epochs'] ?? null) ? $flexBlock['epochs'] : [];

        $oboAccountId = (string) ($flexBlock['account_id'] ?? '');
        $oboCompanyId = (string) ($flexBlock['active_company_id'] ?? '');
        $oboRoleId = (string) ($flexBlock['active_role_id'] ?? '');
        $oboSeatId = (string) ($flexBlock['app_seat_allocation_id'] ?? '');
        $oboSeatAccessMode = (string) ($flexBlock['seat_access_mode'] ?? 'read_only_degraded');
        $rawScopes = is_array($flexBlock['granted_scopes'] ?? null) ? $flexBlock['granted_scopes'] : [];
        $grantedScopes = array_values(array_filter($rawScopes, static fn (mixed $s): bool => is_string($s) && $s !== ''));

        $live = $this->resolveLiveStateOrFail($internalCtx, $exchangeId, $correlationId, $appSlug, $placementCode, $startedAt);
        $this->assertLiveBindingMatchesToken(
            live: $live,
            ctx: $internalCtx,
            oboAccountId: $oboAccountId,
            oboCompanyId: $oboCompanyId,
            oboRoleId: $oboRoleId,
            oboSeatId: $oboSeatId,
            oboRevEpoch: (int) ($epochs['rev_epoch'] ?? 0),
            oboPolicyEpoch: (int) ($epochs['policy_epoch'] ?? 0),
            oboRoleEpoch: (int) ($epochs['role_epoch'] ?? 0),
            oboAppSeatEpoch: (int) ($epochs['app_seat_epoch'] ?? 0),
            now: $now,
            exchangeId: $exchangeId,
            correlationId: $correlationId,
            appSlug: $appSlug,
            placementCode: $placementCode,
            startedAt: $startedAt,
        );

        /** @var int $aifinaPolicyEpoch */
        $aifinaPolicyEpoch = $live['aifina_policy_epoch'];
        $contextHandle = 'obo_ctx_'.UuidV7::generate();

        $this->oboContexts[$contextHandle] = [
            'context_handle' => $contextHandle,
            'exchange_id' => $exchangeId,
            'access_token' => $redeemed['access_token'],
            'account_id' => $oboAccountId,
            'company_id' => $oboCompanyId,
            'actor_user_id' => $oboSub,
            'active_role_id' => $oboRoleId,
            'installed_app_id' => $live['installed_app_id'],
            'app_slug' => $appSlug,
            'placement_code' => $placementCode,
            'app_seat_allocation_id' => $live['app_seat_allocation_id'],
            'seat_access_mode' => $oboSeatAccessMode,
            'granted_scopes' => $grantedScopes,
            'rev_epoch' => $live['rev_epoch'],
            'crm_policy_epoch' => $live['policy_epoch'],
            'aifina_policy_epoch' => $aifinaPolicyEpoch,
            'role_epoch' => $live['role_epoch'],
            'app_seat_epoch' => $live['app_seat_epoch'],
            'assignment_version' => $live['assignment_version'],
            'app_grant_epoch' => $live['app_grant_epoch'],
            'issued_at_unix' => $oboIat,
            'expires_at_unix' => $oboExp,
            'status' => 'active',
        ];

        $exchange = $this->exchanges[$exchangeId];
        $exchange['context_handle'] = $contextHandle;
        $exchange['status'] = 'active';
        $exchange['crm_policy_epoch'] = $live['policy_epoch'];
        $exchange['aifina_policy_epoch'] = $aifinaPolicyEpoch;
        $exchange['role_epoch'] = $live['role_epoch'];
        $exchange['app_seat_epoch'] = $live['app_seat_epoch'];
        $exchange['assignment_version'] = $live['assignment_version'];
        $exchange['app_grant_epoch'] = $live['app_grant_epoch'];
        $exchange['updated_at_unix'] = $nowUnix;
        $this->exchanges[$exchangeId] = $exchange;

        $this->emitLog(
            correlationId: $correlationId,
            operation: 'sibling.open_context',
            outcome: 'active',
            errorCode: null,
            contextHandle: $contextHandle,
            ctx: $internalCtx,
            appSlug: $appSlug,
            placementCode: $placementCode,
            versions: $this->extractSafeVersions($live),
            startedAt: $startedAt,
        );

        return [
            'context_handle' => $contextHandle,
            'exchange_id' => $exchangeId,
            'status' => 'active',
            'scope' => [
                'account_id' => $oboAccountId,
                'company_id' => $oboCompanyId,
                'installed_app_id' => $live['installed_app_id'],
                'placement_code' => $placementCode,
                'seat_access_mode' => $oboSeatAccessMode,
                'granted_scopes' => $grantedScopes,
            ],
            'versions' => $this->extractSafeVersions($live),
            'expires_at_unix' => $oboExp,
            'max_ttl_seconds' => SiblingSsoDelegationService::OBO_ACCESS_TOKEN_TTL_SECONDS,
        ];
    }

    /**
     * Re-verifies an active server-only OBO context before any delegated read.
     * Immediately purges the stored OBO token upon expiry, resolver failure, or ANY drift
     * in role, seat, assignment version, grant epoch, CRM epoch (`c4`), or Aifina epoch (`p7`).
     *
     * @return array{
     *   context_handle: string,
     *   status: 'active',
     *   scope: array{
     *     account_id: string,
     *     company_id: string,
     *     installed_app_id: string,
     *     placement_code: string,
     *     seat_access_mode: string,
     *     granted_scopes: list<string>
     *   },
     *   versions: array{
     *     crm_policy_epoch: int,
     *     aifina_policy_epoch: int,
     *     rev_epoch: int,
     *     role_epoch: int,
     *     app_seat_epoch: int,
     *     assignment_version: int,
     *     app_grant_epoch: int
     *   },
     *   expires_at_unix: int
     * }
     */
    #[\NoDiscard]
    public function assertActiveServerContext(string $contextHandle, OperationContext $ctx): array
    {
        $startedAt = hrtime(true);
        $correlationId = $ctx->operationId->value;
        $entry = $this->oboContexts[$contextHandle] ?? null;
        if ($entry === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_context_closed',
                detail: 'Server-side sibling delegation context is closed or unknown; start a fresh exchange.',
                httpStatusOverride: 401,
            );
        }

        $now = $this->nowUtc();
        $nowUnix = $now->getTimestamp();
        if ($nowUnix >= $entry['expires_at_unix']) {
            $this->closeContext($contextHandle, 'auth.sibling_obo_expired');
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_obo_expired',
                detail: 'Server-side sibling OBO delegation reached its 900s maximum lifetime.',
                httpStatusOverride: 401,
            );
        }

        if (
            ! hash_equals($entry['account_id'], $ctx->accountId->value)
            || ! hash_equals($entry['actor_user_id'], $ctx->actorUserId->value)
            || $ctx->activeCompanyId === null
            || ! hash_equals($entry['company_id'], $ctx->activeCompanyId->value)
            || $ctx->activeRoleId === null
            || ! hash_equals($entry['active_role_id'], $ctx->activeRoleId->value)
            || $ctx->policyEpoch !== $entry['crm_policy_epoch']
        ) {
            $this->closeContext($contextHandle, 'auth.sibling_context_scope_changed');
            $this->emitLog($correlationId, 'sibling.assert_context', 'revoked', 'auth.sibling_context_scope_changed', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'auth.sibling_context_scope_changed',
                detail: 'Delegation scope, active role, company, or CRM policy epoch changed; delegation closed before 900s.',
                httpStatusOverride: 409,
            );
        }

        try {
            $live = ($this->liveStateResolver)($ctx);
        } catch (Throwable) {
            $this->closeContext($contextHandle, 'auth.sibling_resolver_unavailable');
            $this->emitLog($correlationId, 'sibling.assert_context', 'revoked', 'auth.sibling_resolver_unavailable', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_resolver_unavailable',
                detail: 'Live sibling version/assignment resolver is unavailable; delegation closed (fail closed).',
                httpStatusOverride: 503,
            );
        }

        $aifinaEpoch = $live['aifina_policy_epoch'] ?? null;
        if (! is_int($aifinaEpoch) || $aifinaEpoch < 0) {
            $this->closeContext($contextHandle, 'auth.sibling_aifina_epoch_unknown');
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_aifina_epoch_unknown',
                detail: 'Aifina policy epoch is unknown; delegation closed (never copy CRM epoch).',
                httpStatusOverride: 503,
            );
        }

        $seatExpiry = $this->parseUtcTimestamp($live['seat_expires_at']);
        if (
            $seatExpiry === null
            || $seatExpiry <= $now
            || ! hash_equals($entry['company_id'], $live['active_company_id'])
            || ! hash_equals($entry['active_role_id'], $live['active_role_id'])
            || ! hash_equals($entry['installed_app_id'], $live['installed_app_id'])
            || ! hash_equals($entry['app_seat_allocation_id'], $live['app_seat_allocation_id'])
        ) {
            $this->closeContext($contextHandle, 'auth.sibling_delegation_revoked');
            $this->emitLog($correlationId, 'sibling.assert_context', 'revoked', 'auth.sibling_delegation_revoked', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_delegation_revoked',
                detail: 'Active role, seat allocation, seat expiry, or installed app changed; delegation terminated before 900s.',
                httpStatusOverride: 403,
            );
        }

        if (
            $live['policy_epoch'] !== $entry['crm_policy_epoch']
            || $aifinaEpoch !== $entry['aifina_policy_epoch']
            || $live['rev_epoch'] !== $entry['rev_epoch']
            || $live['role_epoch'] !== $entry['role_epoch']
            || $live['app_seat_epoch'] !== $entry['app_seat_epoch']
            || $live['assignment_version'] !== $entry['assignment_version']
            || $live['app_grant_epoch'] !== $entry['app_grant_epoch']
        ) {
            $this->closeContext($contextHandle, 'auth.policy_epoch_stale');
            $this->emitLog($correlationId, 'sibling.assert_context', 'revoked', 'auth.policy_epoch_stale', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'auth.policy_epoch_stale',
                detail: 'Sibling policy, role, seat (s6), grant, or assignment version changed; delegation terminated before 900s.',
                context: [
                    'wire_code' => 'axioma.auth.policy_epoch_stale',
                    'current_crm_policy_epoch' => $live['policy_epoch'],
                    'current_aifina_policy_epoch' => $aifinaEpoch,
                    'current_assignment_version' => $live['assignment_version'],
                ],
                httpStatusOverride: 409,
            );
        }

        $safeVersions = $this->extractSafeVersions($live);
        $this->emitLog($correlationId, 'sibling.assert_context', 'allowed', null, $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], $safeVersions, $startedAt);

        return [
            'context_handle' => $contextHandle,
            'status' => 'active',
            'scope' => [
                'account_id' => $entry['account_id'],
                'company_id' => $entry['company_id'],
                'installed_app_id' => $entry['installed_app_id'],
                'placement_code' => $entry['placement_code'],
                'seat_access_mode' => $entry['seat_access_mode'],
                'granted_scopes' => $entry['granted_scopes'],
            ],
            'versions' => $safeVersions,
            'expires_at_unix' => $entry['expires_at_unix'],
        ];
    }

    /**
     * Reconciles an exchange after a lost response or crash.
     * Any pending/uncertain exchange is closed cleanly with zero secrets returned.
     *
     * @return array{
     *   exchange_id: string,
     *   status: 'active'|'uncertain_closed'|'failed_closed'|'revoked'|'unknown',
     *   recovery_action: string,
     *   reason_code: ?string,
     *   versions: array{
     *     crm_policy_epoch: ?int,
     *     aifina_policy_epoch: ?int,
     *     role_epoch: ?int,
     *     app_seat_epoch: ?int,
     *     assignment_version: ?int,
     *     app_grant_epoch: ?int
     *   }
     * }
     */
    #[\NoDiscard]
    public function reconcileExchange(string $exchangeId): array
    {
        $record = $this->exchanges[$exchangeId] ?? null;
        if ($record === null) {
            return [
                'exchange_id' => $exchangeId,
                'status' => 'unknown',
                'recovery_action' => 'start_new_exchange',
                'reason_code' => null,
                'versions' => [
                    'crm_policy_epoch' => null,
                    'aifina_policy_epoch' => null,
                    'role_epoch' => null,
                    'app_seat_epoch' => null,
                    'assignment_version' => null,
                    'app_grant_epoch' => null,
                ],
            ];
        }

        if ($record['status'] === 'pending' || $record['status'] === 'uncertain_outcome') {
            if ($record['context_handle'] !== null) {
                unset($this->oboContexts[$record['context_handle']]);
                $this->exchanges[$exchangeId]['context_handle'] = null;
            }
            $this->exchanges[$exchangeId]['status'] = 'uncertain_closed';
            $this->exchanges[$exchangeId]['updated_at_unix'] = $this->nowUtc()->getTimestamp();
            $record = $this->exchanges[$exchangeId];
        }

        /** @var 'active'|'uncertain_closed'|'failed_closed'|'revoked' $finalStatus */
        $finalStatus = $record['status'];

        return [
            'exchange_id' => $record['exchange_id'],
            'status' => $finalStatus,
            'recovery_action' => $finalStatus === 'active' ? 'continue' : 'start_new_exchange',
            'reason_code' => $record['reason_code'],
            'versions' => [
                'crm_policy_epoch' => $record['crm_policy_epoch'],
                'aifina_policy_epoch' => $record['aifina_policy_epoch'],
                'role_epoch' => $record['role_epoch'],
                'app_seat_epoch' => $record['app_seat_epoch'],
                'assignment_version' => $record['assignment_version'],
                'app_grant_epoch' => $record['app_grant_epoch'],
            ],
        ];
    }

    public function closeContext(string $contextHandle, string $reasonCode = 'manual_close'): void
    {
        $entry = $this->oboContexts[$contextHandle] ?? null;
        unset($this->oboContexts[$contextHandle]);
        if ($entry === null) {
            return;
        }
        $exchangeId = $entry['exchange_id'];
        if (isset($this->exchanges[$exchangeId])) {
            $this->exchanges[$exchangeId]['status'] = 'revoked';
            $this->exchanges[$exchangeId]['context_handle'] = null;
            $this->exchanges[$exchangeId]['reason_code'] = $reasonCode;
            $this->exchanges[$exchangeId]['updated_at_unix'] = $this->nowUtc()->getTimestamp();
        }
    }

    public function closeAllForScope(
        string $accountId,
        string $companyId,
        string $installedAppId,
        string $reasonCode = 'company_reconnect_reset',
    ): int {
        $closed = 0;
        foreach ($this->oboContexts as $handle => $entry) {
            if (
                hash_equals($entry['account_id'], $accountId)
                && hash_equals($entry['company_id'], $companyId)
                && hash_equals($entry['installed_app_id'], $installedAppId)
            ) {
                $this->closeContext($handle, $reasonCode);
                ++$closed;
            }
        }

        return $closed;
    }

    /**
     * Exposes active server context count for audit/rollback verification (zero secrets).
     */
    public function activeContextCount(): int
    {
        return count($this->oboContexts);
    }

    /**
     * Validates browser-facing F1 read-only request via C13 gateway guard (default disabled -> 503).
     *
     * @param array<string, string> $headers
     * @return array{
     *   allowed: true,
     *   operation: string,
     *   upstream_method: string,
     *   upstream_path: string,
     *   forwarded_headers: array<string, string>
     * }
     */
    #[\NoDiscard]
    public function validateBrowserF1Request(
        string $method,
        string $path,
        array $headers,
        ?string $sessionId,
        ?string $expectedCsrfToken,
    ): array {
        return $this->f1GatewayGuard->authorizeBeforeForward(
            $method,
            $path,
            $headers,
            $sessionId,
            $expectedCsrfToken,
        );
    }

    /**
     * Composes C13 Message 3 verification, independent policy epoch check, and single-use replay journal.
     *
     * @param array<string, string> $verifyingKeysByKid
     * @param array<string, array{expires_at_ms: int, method: string, target: string}> $replayStore
     * @param list<string> $allowedIssuers
     * @return array{
     *   header: array{alg: string, crv: string, kid: string, typ: string},
     *   claims: array<string, mixed>,
     *   identity_kind: 'local'|'external',
     *   sibling_policy_epoch: int,
     *   exact_policy_epoch: ?int,
     *   min_policy_epoch: ?int,
     *   actor_kind: string
     * }
     */
    #[\NoDiscard]
    public function verifyMessage3Confirmation(
        string $confirmationToken,
        array $verifyingKeysByKid,
        int $nowUnix,
        int $currentAifinaPolicyEpoch,
        string $method,
        string $targetPath,
        array &$replayStore,
        int $nowMs,
        array $allowedIssuers = [ParitoneSiblingConfirmationV1::DEFAULT_ISSUER],
        string $expectedAudience = ParitoneSiblingConfirmationV1::DEFAULT_AUDIENCE,
    ): array {
        $verified = $this->confirmationCodec->verify(
            token: $confirmationToken,
            verifyingKeysByKid: $verifyingKeysByKid,
            nowUnix: $nowUnix,
            allowedIssuers: $allowedIssuers,
            expectedAudience: $expectedAudience,
        );
        ParitoneSiblingConfirmationV1::checkPolicyEpoch($verified, $currentAifinaPolicyEpoch);
        $jti = (string) ($verified['claims']['jti'] ?? '');
        ParitoneSiblingConfirmationV1::consumeJtiSingleUse($replayStore, $jti, $nowMs, $method, $targetPath);

        return $verified;
    }

    private function toInternalWireContext(OperationContext $ctx): OperationContext
    {
        if ($ctx->channel === 'wire' && $ctx->callerCell === 'crm') {
            return $ctx;
        }

        return new OperationContext(
            accountId: $ctx->accountId,
            activeCompanyId: $ctx->activeCompanyId,
            companyMode: $ctx->companyMode,
            visibleCompanyIds: $ctx->visibleCompanyIds,
            actorUserId: $ctx->actorUserId,
            activeRoleId: $ctx->activeRoleId,
            orgScopeLtree: $ctx->orgScopeLtree,
            licensedAppSlots: $ctx->licensedAppSlots,
            policyEpoch: $ctx->policyEpoch,
            operationId: $ctx->operationId,
            idempotencyKey: $ctx->idempotencyKey,
            traceparent: $ctx->traceparent,
            deadlineMonotonicNs: $ctx->deadlineMonotonicNs,
            channel: 'wire',
            callerCell: 'crm',
        );
    }

    /**
     * @return array{
     *   active_company_id: string,
     *   active_role_id: string,
     *   installed_app_id: string,
     *   app_seat_allocation_id: string,
     *   seat_expires_at: string,
     *   assignment_version: int,
     *   app_grant_epoch: int,
     *   rev_epoch: int,
     *   policy_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   aifina_policy_epoch: ?int
     * }
     */
    private function resolveLiveStateOrFail(
        OperationContext $ctx,
        string $exchangeId,
        string $correlationId,
        string $appSlug,
        string $placementCode,
        int $startedAt,
    ): array {
        try {
            return ($this->liveStateResolver)($ctx);
        } catch (Throwable) {
            $this->failExchangeClosed($exchangeId, 'auth.sibling_resolver_unavailable', $correlationId, $ctx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_resolver_unavailable',
                detail: 'Live sibling version/assignment resolver is unavailable; entry closed (fail closed).',
                httpStatusOverride: 503,
            );
        }
    }

    /**
     * @param array{
     *   active_company_id: string,
     *   active_role_id: string,
     *   installed_app_id: string,
     *   app_seat_allocation_id: string,
     *   seat_expires_at: string,
     *   assignment_version: int,
     *   app_grant_epoch: int,
     *   rev_epoch: int,
     *   policy_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   aifina_policy_epoch: ?int
     * } $live
     */
    private function assertLiveBindingMatchesToken(
        array $live,
        OperationContext $ctx,
        string $oboAccountId,
        string $oboCompanyId,
        string $oboRoleId,
        string $oboSeatId,
        int $oboRevEpoch,
        int $oboPolicyEpoch,
        int $oboRoleEpoch,
        int $oboAppSeatEpoch,
        DateTimeImmutable $now,
        string $exchangeId,
        string $correlationId,
        string $appSlug,
        string $placementCode,
        int $startedAt,
    ): void {
        $aifinaEpoch = $live['aifina_policy_epoch'] ?? null;
        if (! is_int($aifinaEpoch) || $aifinaEpoch < 0) {
            $this->failExchangeClosed($exchangeId, 'auth.sibling_aifina_epoch_unknown', $correlationId, $ctx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_aifina_epoch_unknown',
                detail: 'Aifina policy epoch is unknown or missing (never copy CRM policy_epoch).',
                httpStatusOverride: 503,
            );
        }

        $seatExpiry = $this->parseUtcTimestamp($live['seat_expires_at']);
        if (
            $ctx->activeCompanyId === null
            || $ctx->activeRoleId === null
            || ! hash_equals($ctx->accountId->value, $oboAccountId)
            || ! hash_equals($ctx->activeCompanyId->value, $oboCompanyId)
            || ! hash_equals($ctx->activeRoleId->value, $oboRoleId)
            || ! hash_equals($oboCompanyId, $live['active_company_id'])
            || ! hash_equals($oboRoleId, $live['active_role_id'])
            || ! hash_equals($oboSeatId, $live['app_seat_allocation_id'])
            || $seatExpiry === null
            || $seatExpiry <= $now
        ) {
            $this->failExchangeClosed($exchangeId, 'auth.sibling_live_binding_mismatch', $correlationId, $ctx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_live_binding_mismatch',
                detail: 'Redeemed OBO token binding does not match live company, role, seat, or expiry.',
                httpStatusOverride: 403,
            );
        }

        if (
            $live['policy_epoch'] !== $ctx->policyEpoch
            || $live['policy_epoch'] !== $oboPolicyEpoch
            || $live['rev_epoch'] !== $oboRevEpoch
            || $live['role_epoch'] !== $oboRoleEpoch
            || $live['app_seat_epoch'] !== $oboAppSeatEpoch
            || $live['rev_epoch'] < 1
            || $live['role_epoch'] < 1
            || $live['app_seat_epoch'] < 1
            || $live['assignment_version'] < 1
            || $live['app_grant_epoch'] < 1
        ) {
            $this->failExchangeClosed($exchangeId, 'auth.policy_epoch_stale', $correlationId, $ctx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'auth.policy_epoch_stale',
                detail: 'Redeemed OBO versions do not match live CRM/role/seat/assignment state.',
                httpStatusOverride: 409,
            );
        }
    }

    private function failExchangeClosed(
        string $exchangeId,
        string $errorCode,
        string $correlationId,
        OperationContext $ctx,
        string $appSlug,
        string $placementCode,
        int $startedAt,
    ): void {
        if (isset($this->exchanges[$exchangeId])) {
            $this->exchanges[$exchangeId]['status'] = 'failed_closed';
            $this->exchanges[$exchangeId]['reason_code'] = $errorCode;
            $this->exchanges[$exchangeId]['updated_at_unix'] = $this->nowUtc()->getTimestamp();
        }
        $this->emitLog($correlationId, 'sibling.open_context', 'failed_closed', $errorCode, null, $ctx, $appSlug, $placementCode, null, $startedAt);
    }

    private function purgeMatchingContexts(
        string $accountId,
        string $companyId,
        string $actorUserId,
        string $appSlug,
        string $reasonCode,
    ): void {
        foreach ($this->oboContexts as $handle => $entry) {
            if (
                hash_equals($entry['account_id'], $accountId)
                && hash_equals($entry['company_id'], $companyId)
                && hash_equals($entry['actor_user_id'], $actorUserId)
                && $entry['app_slug'] === $appSlug
            ) {
                $this->closeContext($handle, $reasonCode);
            }
        }
    }

    /**
     * @param array<array-key, mixed> $node
     */
    private function assertZeroPassthrough(array $node): void
    {
        foreach ($node as $key => $value) {
            if (in_array(strtolower((string) $key), self::FORBIDDEN_PASSTHROUGH_KEYS, true)) {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'auth.session_token_passthrough_forbidden',
                    detail: 'Forbidden session credential in redeemed sibling OBO claims.',
                    httpStatusOverride: 403,
                );
            }
            if (is_array($value)) {
                $this->assertZeroPassthrough($value);
            }
        }
    }

    private function assertOutsideDatabaseTransaction(string $method): void
    {
        if ($this->db !== null && $this->db->transactionLevel() > 0) {
            throw new DomainProblem(
                category: ProblemCategory::Internal,
                errorCode: 'vertical_host.external_io_inside_tx_forbidden',
                detail: sprintf('S04 violation: SiblingServerLaunchAdapter::%s() must never run inside an open DB transaction.', $method),
                httpStatusOverride: 500,
            );
        }
    }

    /**
     * @param array{
     *   assignment_version: int,
     *   app_grant_epoch: int,
     *   rev_epoch: int,
     *   policy_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   aifina_policy_epoch: ?int
     * } $live
     * @return array{
     *   crm_policy_epoch: int,
     *   aifina_policy_epoch: int,
     *   rev_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   assignment_version: int,
     *   app_grant_epoch: int
     * }
     */
    private function extractSafeVersions(array $live): array
    {
        return [
            'crm_policy_epoch' => $live['policy_epoch'],
            'aifina_policy_epoch' => (int) $live['aifina_policy_epoch'],
            'rev_epoch' => $live['rev_epoch'],
            'role_epoch' => $live['role_epoch'],
            'app_seat_epoch' => $live['app_seat_epoch'],
            'assignment_version' => $live['assignment_version'],
            'app_grant_epoch' => $live['app_grant_epoch'],
        ];
    }

    /**
     * Emits strictly allowlisted metadata fields (zero tokens, nonces, cookies, amounts, or search text).
     *
     * @param ?array{
     *   crm_policy_epoch: int,
     *   aifina_policy_epoch: int,
     *   rev_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   assignment_version: int,
     *   app_grant_epoch: int
     * } $versions
     */
    private function emitLog(
        string $correlationId,
        string $operation,
        string $outcome,
        ?string $errorCode,
        ?string $contextHandle,
        OperationContext $ctx,
        string $appSlug,
        string $placementCode,
        ?array $versions,
        int $startedAt,
    ): void {
        if ($this->auditLogger === null) {
            return;
        }
        $durationMs = intdiv(max(0, hrtime(true) - $startedAt), 1_000_000);
        ($this->auditLogger)([
            'correlation_id' => $correlationId,
            'operation' => $operation,
            'outcome' => $outcome,
            'error_code' => $errorCode,
            'context_handle' => $contextHandle,
            'account_id' => $ctx->accountId->value,
            'company_id' => $ctx->activeCompanyId?->value,
            'actor_user_id' => $ctx->actorUserId->value,
            'app_slug' => $appSlug,
            'placement_code' => $placementCode,
            'crm_policy_epoch' => $versions['crm_policy_epoch'] ?? $ctx->policyEpoch,
            'aifina_policy_epoch' => $versions['aifina_policy_epoch'] ?? null,
            'role_epoch' => $versions['role_epoch'] ?? null,
            'app_seat_epoch' => $versions['app_seat_epoch'] ?? null,
            'assignment_version' => $versions['assignment_version'] ?? null,
            'app_grant_epoch' => $versions['app_grant_epoch'] ?? null,
            'duration_ms' => $durationMs,
        ]);
    }

    private function parseUtcTimestamp(string $raw): ?DateTimeImmutable
    {
        if (trim($raw) === '') {
            return null;
        }
        try {
            return (new DateTimeImmutable($raw))->setTimezone(new DateTimeZone('UTC'));
        } catch (Throwable) {
            return null;
        }
    }

    private function nowUtc(): DateTimeImmutable
    {
        if ($this->clock !== null) {
            return ($this->clock)()->setTimezone(new DateTimeZone('UTC'));
        }

        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
