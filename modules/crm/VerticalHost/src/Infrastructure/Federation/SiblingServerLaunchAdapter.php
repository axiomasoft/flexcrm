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
    public const string DELEGATED_READ_PROFILE_V1 = 'f1_read_v1';

    private const array FORBIDDEN_PASSTHROUGH_KEYS = [
        'crm_session_token',
        'session_token',
        'session_id',
        'refresh_token',
        'cookie',
        'authorization',
    ];

    /** @var list<string> */
    private const array ALLOWED_BINDING_KEYS = [
        'assignment_epoch',
        'body_sha256',
        'mapping_version',
        'method',
        'operation',
        'profile',
        'seat_allocation_id',
        'seat_epoch',
        'target',
    ];

    /** @var array<string, string> Last upstream response headers (cleared on every call, internal to C16b validation). */
    private array $lastResponseHeaders = [];

    /** @var array<string, true> SHA-256 digests of redeemed CRM launch tokens (never raw tokens). */
    private array $redeemedLaunchTokenHashes = [];

    /** @var array<string, int> Emitted Message 3 confirmation JTIs mapped to expiry epoch milliseconds. */
    private array $emittedConfirmationJtis = [];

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
     *   sso_app_grant_epoch: int,
     *   mapping_version: ?int,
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
     *   aifina_policy_epoch: ?int,
     *   mapping_version?: int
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
     * @param ?Closure(array{
     *   iss: string,
     *   aud: string,
     *   jti: string,
     *   iat: int,
     *   exp: int,
     *   account_id: string,
     *   company_id: string,
     *   subject_id: string,
     *   active_role_id: string,
     *   actor_kind: string,
     *   sibling_policy_epoch: int,
     *   aifina_policy_epoch: int,
     *   request_binding: array{
     *     profile: string,
     *     method: string,
     *     operation: string,
     *     target: string,
     *     body_sha256: string,
     *     mapping_version: int,
     *     assignment_epoch: int,
     *     seat_allocation_id: string,
     *     seat_epoch: int
     *   }
     * }): string $confirmationIssuer
     * @param ?Closure(): array<string, string> $verifyingKeysProvider
     * @param ?Closure(string, int, string, string): void $replayJournalChecker
     * @param ?Closure(string, string, array<string, string>, string): array{
     *   status: int,
     *   body: string,
     *   headers?: array<string, string>
     * } $httpTransport
     * @param ?Closure(OperationContext, string, string): bool $dealAccessChecker
     * @param list<string> $allowedIssuers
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
        private readonly ?Closure $confirmationIssuer = null,
        private readonly ?Closure $verifyingKeysProvider = null,
        private readonly ?Closure $replayJournalChecker = null,
        private readonly ?Closure $httpTransport = null,
        private readonly array $allowedIssuers = [ParitoneSiblingConfirmationV1::DEFAULT_ISSUER],
        private readonly string $expectedAudience = ParitoneSiblingConfirmationV1::DEFAULT_AUDIENCE,
        private readonly int $confirmationTtlSeconds = ParitoneSiblingConfirmationV1::MAX_TOKEN_TTL_SEC,
        private bool $f1DelegatedReadEnabled = false,
        private readonly string $defaultActorKind = 'human',
        private readonly ?Closure $dealAccessChecker = null,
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

            // Remember only the SHA-256 digest of the CRM launch token so it can never be forwarded as Message 3.
            $this->redeemedLaunchTokenHashes[hash('sha256', $issued->launchToken)] = true;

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
        $oboAppGrantEpoch = (int) ($epochs['app_grant_epoch'] ?? 0);
        if ($oboAppGrantEpoch < 1) {
            $this->failExchangeClosed($exchangeId, 'auth.sibling_obo_claims_invalid', $correlationId, $internalCtx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_obo_claims_invalid',
                detail: 'Redeemed server OBO token is missing a valid app_grant_epoch claim.',
                httpStatusOverride: 401,
            );
        }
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
        try {
            $isInstalledAppReadable = $this->ssoService->isInstalledAppReadable($oboAccountId, $appSlug, $live['installed_app_id']);
        } catch (Throwable) {
            $this->failExchangeClosed($exchangeId, 'auth.sibling_grant_state_unavailable', $correlationId, $internalCtx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_grant_state_unavailable',
                detail: 'Sibling application installation state is unavailable; entry closed (fail closed).',
                httpStatusOverride: 503,
            );
        }

        if (! $isInstalledAppReadable) {
            $this->failExchangeClosed($exchangeId, 'vertical_host.app_not_active', $correlationId, $internalCtx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'vertical_host.app_not_active',
                detail: 'Sibling application is no longer installed in a readable state.',
                httpStatusOverride: 409,
            );
        }

        try {
            $ssoGrantEpoch = $this->ssoService->currentAppGrantEpoch($oboAccountId, $live['installed_app_id']);
        } catch (Throwable) {
            $this->failExchangeClosed($exchangeId, 'auth.sibling_grant_state_unavailable', $correlationId, $internalCtx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_grant_state_unavailable',
                detail: 'Sibling app grant epoch state is unavailable; entry closed (fail closed).',
                httpStatusOverride: 503,
            );
        }

        if ($ssoGrantEpoch > $oboAppGrantEpoch) {
            $this->failExchangeClosed($exchangeId, 'auth.sibling_grant_epoch_revoked', $correlationId, $internalCtx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_grant_epoch_revoked',
                detail: 'Sibling app grant epoch advanced between launch redemption and context activation; old grant closed regardless of webhook delivery.',
                context: [
                    'issued_epoch' => $oboAppGrantEpoch,
                    'current_epoch' => $ssoGrantEpoch,
                ],
                httpStatusOverride: 401,
            );
        }

        if ($ssoGrantEpoch !== $oboAppGrantEpoch || $live['app_grant_epoch'] !== $ssoGrantEpoch) {
            $this->failExchangeClosed($exchangeId, 'auth.policy_epoch_stale', $correlationId, $internalCtx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'auth.policy_epoch_stale',
                detail: 'Live app_grant_epoch does not match authoritative SSO app_grant_epoch or redeemed token grant epoch.',
                context: [
                    'issued_epoch' => $oboAppGrantEpoch,
                    'live_epoch' => $live['app_grant_epoch'],
                    'current_epoch' => $ssoGrantEpoch,
                ],
                httpStatusOverride: 409,
            );
        }
        $initialMappingVersion = isset($live['mapping_version']) && $live['mapping_version'] >= 1
            ? $live['mapping_version']
            : null;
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
            'sso_app_grant_epoch' => $ssoGrantEpoch,
            'mapping_version' => $initialMappingVersion,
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

        $this->assertSsoGrantAndInstallationActive($contextHandle, $entry, $ctx, 'sibling.assert_context', $correlationId, $startedAt);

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
        if (! is_int($aifinaEpoch) || $aifinaEpoch < 1) {
            $this->closeContext($contextHandle, 'auth.sibling_aifina_epoch_unknown');
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_aifina_epoch_unknown',
                detail: 'Aifina policy epoch is unknown or non-positive; delegation closed (never copy CRM epoch).',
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

        if ($entry['mapping_version'] !== null) {
            $liveMapping = $live['mapping_version'] ?? null;
            if (! is_int($liveMapping) || $liveMapping < 1) {
                $this->closeContext($contextHandle, 'auth.sibling_mapping_version_unknown');
                $this->emitLog($correlationId, 'sibling.assert_context', 'revoked', 'auth.sibling_mapping_version_unknown', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'auth.sibling_mapping_version_unknown',
                    detail: 'Confirmed company link mapping version (m) is unknown or non-positive; delegation closed.',
                    httpStatusOverride: 503,
                );
            }
            if ($liveMapping !== $entry['mapping_version']) {
                $this->closeContext($contextHandle, 'auth.policy_epoch_stale');
                $this->emitLog($correlationId, 'sibling.assert_context', 'revoked', 'auth.policy_epoch_stale', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
                throw new DomainProblem(
                    category: ProblemCategory::PreconditionFailed,
                    errorCode: 'auth.policy_epoch_stale',
                    detail: 'Confirmed company link mapping version changed; delegation terminated before 900s.',
                    context: ['wire_code' => 'axioma.auth.policy_epoch_stale'],
                    httpStatusOverride: 409,
                );
            }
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

    public function closeAllForInstallation(
        string $accountId,
        string $installedAppId,
        string $reasonCode = 'app_grant_epoch_revoked',
    ): int {
        $closed = 0;
        foreach ($this->oboContexts as $handle => $entry) {
            if (
                hash_equals($entry['account_id'], $accountId)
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

    public function isF1DelegatedReadEnabled(): bool
    {
        return $this->f1DelegatedReadEnabled;
    }

    public function setF1DelegatedReadEnabled(bool $enabled): void
    {
        $this->f1DelegatedReadEnabled = $enabled;
    }

    /**
     * Resolves the canonical F1 read-only operation identifier shared with `aifina_bridges::sibling::delegated_read_operation`.
     */
    #[\NoDiscard]
    public static function resolveDelegatedReadOperation(string $method, string $path): ?string
    {
        $rule = self::matchDelegatedReadRule($method, $path);

        return $rule['operation'] ?? null;
    }

    /**
     * Executes a single delegated F1 read operation using an active server-only OBO context (`C15b`).
     *
     * Requests a fresh single-use Paritone v1 Message 3 confirmation (`<= 45s`, distinct `jti`)
     * bound to the exact `(method, operation, target, body_sha256, mapping_version, assignment_epoch,
     * seat_allocation_id, seat_epoch)` and independent `sibling_policy_epoch` (`c4`) / `aifina_policy_epoch` (`p7`).
     *
     * Strictly verifies the confirmation signature, key ID, type, audience, TTL, binding, and replay journal
     * BEFORE sending the request to the upstream API with ONLY `X-Axioma-Sibling-Token` (never CRM
     * `launch_token`, OBO `access_token`, cookies, or session credentials).
     *
     * @return array{
     *   status: int,
     *   operation: string,
     *   target: string,
     *   body: string,
     *   kid: string,
     *   jti: string,
     *   confirmation_expires_at_unix: int,
     *   obo_expires_at_unix: int,
     *   versions: array{
     *     crm_policy_epoch: int,
     *     aifina_policy_epoch: int,
     *     rev_epoch: int,
     *     role_epoch: int,
     *     app_seat_epoch: int,
     *     assignment_version: int,
     *     app_grant_epoch: int,
     *     mapping_version: int
     *   }
     * }
     */
    #[\NoDiscard]
    public function executeDelegatedRead(
        string $contextHandle,
        OperationContext $ctx,
        string $method,
        string $target,
        string $rawBody = '',
    ): array {
        $startedAt = hrtime(true);
        $correlationId = $ctx->operationId->value;
        $upperMethod = strtoupper(trim($method));

        // 1. Default-disabled F1 profile gate (fail closed for safe rollback).
        if (! $this->f1DelegatedReadEnabled) {
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'sibling.f1_profile_disabled',
                detail: 'F1 delegated read adapter is disabled.',
                httpStatusOverride: 503,
            );
        }

        // 2. Validate method + canonical path + query strictly BEFORE touching issuer or upstream.
        [$path, $exactTarget] = $this->parseAndValidateTarget($target);
        if (
            $path === '/mcp/v1'
            || $path === '/mcp'
            || str_starts_with($path, '/mcp/')
            || str_ends_with($path, '/mcp')
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sibling.f1_mcp_forbidden',
                detail: 'MCP endpoints are outside the F1 delegated-read contract.',
                httpStatusOverride: 403,
            );
        }

        $rule = self::matchDelegatedReadRule($upperMethod, $path);
        if ($rule === null) {
            if ($upperMethod !== 'GET' && $upperMethod !== 'HEAD') {
                throw new DomainProblem(
                    category: ProblemCategory::Authorization,
                    errorCode: 'sibling.f1_write_forbidden',
                    detail: sprintf('Mutating or unregistered %s request to "%s" is forbidden in F1 delegated read.', $upperMethod, $path),
                    httpStatusOverride: 403,
                );
            }
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sibling.route_forbidden',
                detail: sprintf('Route "%s %s" is not allowlisted in F1 delegated read.', $upperMethod, $path),
                httpStatusOverride: 403,
            );
        }

        $operation = $rule['operation'];
        $expectedAccept = $rule['accept'];

        // 3. Re-verify active server-only OBO context (900s, scope, role, seat, c4, p7, assignment, grant, s6).
        $activeContext = $this->assertActiveServerContext($contextHandle, $ctx);
        $entry = $this->oboContexts[$contextHandle] ?? null;
        if ($entry === null) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_context_closed',
                detail: 'Server-side sibling delegation context is closed.',
                httpStatusOverride: 401,
            );
        }

        // 4. Resolve and strictly validate positive live versions (including mapping_version >= 1 and p7 >= 1).
        $live = $this->resolveLiveStateForRead($contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], $correlationId, $startedAt);
        $mappingVersion = $live['mapping_version'] ?? null;
        if (! is_int($mappingVersion) || $mappingVersion < 1) {
            $this->closeContext($contextHandle, 'auth.sibling_mapping_version_unknown');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_mapping_version_unknown', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_mapping_version_unknown',
                detail: 'Confirmed company link mapping version (m) is unknown or non-positive; delegation closed.',
                httpStatusOverride: 503,
            );
        }
        if ($entry['mapping_version'] !== null && $mappingVersion !== $entry['mapping_version']) {
            $this->closeContext($contextHandle, 'auth.policy_epoch_stale');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.policy_epoch_stale', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'auth.policy_epoch_stale',
                detail: 'Confirmed company link mapping version changed; delegation closed before forwarding.',
                context: ['wire_code' => 'axioma.auth.policy_epoch_stale'],
                httpStatusOverride: 409,
            );
        }
        if ($entry['mapping_version'] === null) {
            $this->oboContexts[$contextHandle]['mapping_version'] = $mappingVersion;
            $entry['mapping_version'] = $mappingVersion;
        }
        $this->assertPositiveReadVersions($contextHandle, $entry, $live, $ctx, $operation, $correlationId, $startedAt);

        // 5. S04: external issuer / transport I/O strictly forbidden inside an open DB transaction.
        $this->assertOutsideDatabaseTransaction('executeDelegatedRead');

        // 6. Validate issuer TTL configuration, issuer availability, and verifying key ring.
        if ($this->confirmationTtlSeconds < 1 || $this->confirmationTtlSeconds > ParitoneSiblingConfirmationV1::MAX_TOKEN_TTL_SEC) {
            $this->closeContext($contextHandle, 'auth.sibling_confirmation_ttl_invalid');
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_confirmation_ttl_invalid',
                detail: 'Configured Message 3 confirmation TTL must be within 1..=45 seconds.',
                httpStatusOverride: 401,
            );
        }

        if ($this->confirmationIssuer === null) {
            $this->closeContext($contextHandle, 'auth.sibling_issuer_unavailable');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_issuer_unavailable', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_issuer_unavailable',
                detail: 'Trusted sibling confirmation issuer is not configured; delegation closed.',
                httpStatusOverride: 503,
            );
        }

        $verifyingKeys = $this->resolveVerifyingKeysOrClose($contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], $operation, $correlationId, $startedAt);

        // 7. Build explicit F1 DelegatedReadBinding and request fresh single-use C13 confirmation.
        $now = $this->nowUtc();
        $nowUnix = $now->getTimestamp();
        $nowMs = $nowUnix * 1000;
        $bodySha256 = hash('sha256', $rawBody);
        /** @var int $aifinaEpoch */
        $aifinaEpoch = $live['aifina_policy_epoch'];

        $expectedBinding = [
            'profile' => self::DELEGATED_READ_PROFILE_V1,
            'method' => $upperMethod,
            'operation' => $operation,
            'target' => $exactTarget,
            'body_sha256' => $bodySha256,
            'mapping_version' => $mappingVersion,
            'assignment_epoch' => $live['assignment_version'],
            'seat_allocation_id' => $live['app_seat_allocation_id'],
            'seat_epoch' => $live['app_seat_epoch'],
        ];

        $issuerRequest = [
            'iss' => $this->allowedIssuers[0] ?? ParitoneSiblingConfirmationV1::DEFAULT_ISSUER,
            'aud' => $this->expectedAudience,
            'jti' => UuidV7::generate(),
            'iat' => $nowUnix,
            'exp' => $nowUnix + $this->confirmationTtlSeconds,
            'account_id' => $entry['account_id'],
            'company_id' => $entry['company_id'],
            'subject_id' => $entry['actor_user_id'],
            'active_role_id' => $entry['active_role_id'],
            'actor_kind' => $this->defaultActorKind,
            'sibling_policy_epoch' => $live['policy_epoch'],
            'aifina_policy_epoch' => $aifinaEpoch,
            'request_binding' => $expectedBinding,
        ];

        try {
            $confirmationToken = ($this->confirmationIssuer)($issuerRequest);
        } catch (Throwable) {
            $this->closeContext($contextHandle, 'auth.sibling_issuer_unavailable');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_issuer_unavailable', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_issuer_unavailable',
                detail: 'Trusted sibling confirmation issuer is unavailable; delegation closed.',
                httpStatusOverride: 503,
            );
        }

        if (trim($confirmationToken) === '') {
            $this->closeContext($contextHandle, 'auth.sibling_issuer_unavailable');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_issuer_unavailable', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_issuer_unavailable',
                detail: 'Trusted sibling confirmation issuer returned an empty token; delegation closed.',
                httpStatusOverride: 503,
            );
        }

        // 8. Refuse direct CRM launch_token or OBO access_token before parsing.
        if (
            hash_equals($entry['access_token'], $confirmationToken)
            || isset($this->redeemedLaunchTokenHashes[hash('sha256', $confirmationToken)])
        ) {
            $this->closeContext($contextHandle, 'auth.sibling_direct_ticket_forbidden');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_direct_ticket_forbidden', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_direct_ticket_forbidden',
                detail: 'CRM launch_token or OBO access_token must never be forwarded as a Message 3 confirmation.',
                httpStatusOverride: 403,
            );
        }

        // 9. Independently verify Paritone v1 JWS, exact epochs, identity scope, TTL (no skew expansion), and request_binding.
        try {
            $verified = $this->confirmationCodec->verify(
                token: $confirmationToken,
                verifyingKeysByKid: $verifyingKeys,
                nowUnix: $nowUnix,
                allowedIssuers: $this->allowedIssuers,
                expectedAudience: $this->expectedAudience,
            );
        } catch (DomainProblem $e) {
            $this->closeContext($contextHandle, $e->errorCode);
            $this->emitLog($correlationId, $operation, 'revoked', $e->errorCode, $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw $e;
        }

        $claims = $verified['claims'];
        $iat = (int) $claims['iat'];
        $exp = (int) $claims['exp'];
        if (($exp - $iat) < 1 || ($exp - $iat) > ParitoneSiblingConfirmationV1::MAX_TOKEN_TTL_SEC || $nowUnix >= $exp) {
            $this->closeContext($contextHandle, 'auth.sibling_confirmation_window_invalid');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_confirmation_window_invalid', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_confirmation_window_invalid',
                detail: 'Message 3 confirmation exceeds 45s TTL or is already expired (no skew expansion on dispatch).',
                httpStatusOverride: 401,
            );
        }

        if ($verified['min_policy_epoch'] !== null || $verified['exact_policy_epoch'] === null) {
            $this->closeContext($contextHandle, 'auth.sibling_exact_epoch_required');
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_exact_epoch_required',
                detail: 'F1 delegated read requires an exact positive aifina_policy_epoch (minimum-only is rejected).',
                httpStatusOverride: 401,
            );
        }

        if (
            $verified['sibling_policy_epoch'] < 1
            || $verified['exact_policy_epoch'] < 1
            || $verified['sibling_policy_epoch'] !== $live['policy_epoch']
            || $verified['exact_policy_epoch'] !== $aifinaEpoch
        ) {
            $this->closeContext($contextHandle, 'auth.policy_epoch_stale');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.policy_epoch_stale', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'auth.policy_epoch_stale',
                detail: 'Confirmation sibling_policy_epoch or aifina_policy_epoch is stale or non-positive.',
                context: [
                    'wire_code' => 'axioma.auth.policy_epoch_stale',
                    'current_crm_policy_epoch' => $live['policy_epoch'],
                    'current_aifina_policy_epoch' => $aifinaEpoch,
                ],
                httpStatusOverride: 409,
            );
        }

        if (
            ! hash_equals($entry['account_id'], (string) $claims['account_id'])
            || ! hash_equals($entry['company_id'], (string) $claims['company_id'])
            || ! hash_equals($entry['actor_user_id'], (string) $claims['subject_id'])
            || ! hash_equals($entry['active_role_id'], (string) $claims['active_role_id'])
            || ! hash_equals($this->defaultActorKind, $verified['actor_kind'])
        ) {
            $this->closeContext($contextHandle, 'auth.sibling_confirmation_scope_mismatch');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_confirmation_scope_mismatch', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_confirmation_scope_mismatch',
                detail: 'Message 3 confirmation identity or role claims do not match the active OBO delegation.',
                httpStatusOverride: 403,
            );
        }

        $this->assertRequestBindingExact($claims['request_binding'] ?? null, $expectedBinding, $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], $operation, $correlationId, $startedAt);

        // 10. Enforce single-use JTI uniqueness locally and via external replay journal (fail closed if unavailable).
        $jti = (string) $claims['jti'];
        $this->pruneEmittedJtis($nowMs);
        if (isset($this->emittedConfirmationJtis[$jti])) {
            $this->closeContext($contextHandle, 'auth.sibling_token_replayed');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_token_replayed', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_token_replayed',
                detail: 'Issuer returned a duplicate confirmation JTI; delegation closed.',
                context: ['wire_code' => 'axioma.auth.sibling_token_replayed', 'jti' => $jti],
                httpStatusOverride: 401,
            );
        }

        if ($this->replayJournalChecker !== null) {
            try {
                ($this->replayJournalChecker)($jti, $nowMs, $upperMethod, $exactTarget);
            } catch (DomainProblem $e) {
                $this->closeContext($contextHandle, $e->httpStatus() === 401 ? $e->errorCode : 'auth.sibling_replay_journal_unavailable');
                $this->emitLog($correlationId, $operation, 'revoked', $e->httpStatus() === 401 ? $e->errorCode : 'auth.sibling_replay_journal_unavailable', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
                if ($e->httpStatus() === 401) {
                    throw $e;
                }
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'auth.sibling_replay_journal_unavailable',
                    detail: 'Sibling replay journal is unavailable; delegation closed (fail closed).',
                    httpStatusOverride: 503,
                );
            } catch (Throwable) {
                $this->closeContext($contextHandle, 'auth.sibling_replay_journal_unavailable');
                $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_replay_journal_unavailable', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
                throw new DomainProblem(
                    category: ProblemCategory::Unavailable,
                    errorCode: 'auth.sibling_replay_journal_unavailable',
                    detail: 'Sibling replay journal is unavailable; delegation closed (fail closed).',
                    httpStatusOverride: 503,
                );
            }
        }
        $this->emittedConfirmationJtis[$jti] = $nowMs + ParitoneSiblingConfirmationV1::JTI_RETENTION_MS;

        // 11. Post-issuer TOCTOU re-check before dispatching to upstream API.
        $postNow = $this->nowUtc();
        $postNowUnix = $postNow->getTimestamp();
        if ($postNowUnix >= $exp || $postNowUnix >= $entry['expires_at_unix']) {
            $this->closeContext($contextHandle, 'auth.sibling_confirmation_window_invalid');
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_confirmation_window_invalid',
                detail: 'Confirmation or OBO delegation expired before dispatch.',
                httpStatusOverride: 401,
            );
        }
        $this->assertSsoGrantAndInstallationActive($contextHandle, $entry, $ctx, $operation, $correlationId, $startedAt);
        $postLive = $this->resolveLiveStateForRead($contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], $correlationId, $startedAt);
        $this->assertPositiveReadVersions($contextHandle, $entry, $postLive, $ctx, $operation, $correlationId, $startedAt);
        if (($postLive['mapping_version'] ?? null) !== $mappingVersion) {
            $this->closeContext($contextHandle, 'auth.policy_epoch_stale');
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'auth.policy_epoch_stale',
                detail: 'Confirmed company link mapping version changed during confirmation issuance.',
                context: ['wire_code' => 'axioma.auth.policy_epoch_stale'],
                httpStatusOverride: 409,
            );
        }

        // 12. Build clean outbound headers: ONLY X-Axioma-Sibling-Token (no launch_token, OBO access_token, Cookie, Authorization).
        if ($this->httpTransport === null) {
            $this->closeContext($contextHandle, 'auth.sibling_transport_unconfigured');
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_transport_unconfigured',
                detail: 'Sibling HTTP transport is not configured.',
                httpStatusOverride: 503,
            );
        }

        $outboundHeaders = [
            ParitoneSiblingConfirmationV1::CANONICAL_HEADER => $confirmationToken,
            'X-Correlation-Id' => $correlationId,
            'Accept' => $expectedAccept,
        ];
        if ($upperMethod === 'POST') {
            $outboundHeaders['Content-Type'] = 'application/json';
        }

        $this->lastResponseHeaders = [];
        try {
            $response = ($this->httpTransport)($upperMethod, $exactTarget, $outboundHeaders, $rawBody);
        } catch (Throwable) {
            $this->closeContext($contextHandle, 'auth.sibling_upstream_unavailable');
            $this->emitLog($correlationId, $operation, 'uncertain_outcome', 'auth.sibling_upstream_unavailable', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_upstream_unavailable',
                detail: 'Sibling API transport failed; disputed delegation closed.',
                httpStatusOverride: 503,
            );
        }

        $this->lastResponseHeaders = $response['headers'] ?? [];
        if ($this->lastResponseHeaders !== []) {
            SiblingF1ReadRouteRegistry::assertResponseContentType($operation, $this->lastResponseHeaders, requireHeader: false);
        }

        $status = $response['status'];
        if (in_array($status, [401, 403, 409, 502, 503, 504], true)) {
            $errorCode = match ($status) {
                401 => 'auth.sibling_upstream_unauthenticated',
                403 => 'auth.sibling_upstream_forbidden',
                409 => 'auth.policy_epoch_stale',
                default => 'auth.sibling_upstream_unavailable',
            };
            $category = match ($status) {
                401 => ProblemCategory::Authentication,
                403 => ProblemCategory::Authorization,
                409 => ProblemCategory::PreconditionFailed,
                default => ProblemCategory::Unavailable,
            };
            $this->closeContext($contextHandle, $errorCode);
            $this->emitLog($correlationId, $operation, 'revoked', $errorCode, $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: $category,
                errorCode: $errorCode,
                detail: sprintf('Sibling API rejected delegated read with HTTP %d; delegation closed.', $status),
                httpStatusOverride: $status,
            );
        }

        // 13. Post-response re-verification before handing back an already-received response (C36a, Z281).
        if (! isset($this->oboContexts[$contextHandle])) {
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_context_closed',
                detail: 'Server-side sibling delegation context was closed while upstream response was in flight; response discarded.',
                httpStatusOverride: 401,
            );
        }
        $afterNowUnix = $this->nowUtc()->getTimestamp();
        if ($afterNowUnix >= $exp || $afterNowUnix >= $entry['expires_at_unix']) {
            $this->closeContext($contextHandle, 'auth.sibling_confirmation_window_invalid');
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_confirmation_window_invalid',
                detail: 'Confirmation or OBO delegation expired while upstream response was in flight; response discarded.',
                httpStatusOverride: 401,
            );
        }
        $this->assertSsoGrantAndInstallationActive($contextHandle, $entry, $ctx, $operation, $correlationId, $startedAt);
        $afterLive = $this->resolveLiveStateForRead($contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], $correlationId, $startedAt);
        $afterAifinaEpoch = $afterLive['aifina_policy_epoch'] ?? null;
        $afterSeatExpiry = $this->parseUtcTimestamp($afterLive['seat_expires_at']);
        if (
            ! is_int($afterAifinaEpoch)
            || $afterAifinaEpoch < 1
            || $afterSeatExpiry === null
            || $afterSeatExpiry <= $this->nowUtc()
            || ! hash_equals($entry['company_id'], $afterLive['active_company_id'])
            || ! hash_equals($entry['active_role_id'], $afterLive['active_role_id'])
            || ! hash_equals($entry['installed_app_id'], $afterLive['installed_app_id'])
            || ! hash_equals($entry['app_seat_allocation_id'], $afterLive['app_seat_allocation_id'])
            || $afterLive['policy_epoch'] !== $entry['crm_policy_epoch']
            || $afterAifinaEpoch !== $entry['aifina_policy_epoch']
            || $afterLive['rev_epoch'] !== $entry['rev_epoch']
            || $afterLive['role_epoch'] !== $entry['role_epoch']
            || $afterLive['app_seat_epoch'] !== $entry['app_seat_epoch']
            || $afterLive['assignment_version'] !== $entry['assignment_version']
            || $afterLive['app_grant_epoch'] !== $entry['app_grant_epoch']
            || ($afterLive['mapping_version'] ?? null) !== $mappingVersion
        ) {
            $this->closeContext($contextHandle, 'sibling.response_scope_changed');
            $this->emitLog($correlationId, $operation, 'revoked', 'sibling.response_scope_changed', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'sibling.response_scope_changed',
                detail: 'Active scope, role, seat, installation, grant, or mapping changed while upstream response was in flight; response discarded.',
                httpStatusOverride: 409,
            );
        }

        $safeVersions = [
            ...$activeContext['versions'],
            'mapping_version' => $mappingVersion,
        ];
        $this->emitLog(
            correlationId: $correlationId,
            operation: 'sibling.delegated_read.'.$operation,
            outcome: 'allowed',
            errorCode: null,
            contextHandle: $contextHandle,
            ctx: $ctx,
            appSlug: $entry['app_slug'],
            placementCode: $entry['placement_code'],
            versions: $activeContext['versions'],
            startedAt: $startedAt,
        );

        return [
            'status' => $status,
            'operation' => $operation,
            'target' => $exactTarget,
            'body' => $response['body'],
            'kid' => $verified['header']['kid'],
            'jti' => $jti,
            'confirmation_expires_at_unix' => $exp,
            'obo_expires_at_unix' => $entry['expires_at_unix'],
            'versions' => $safeVersions,
        ];
    }

    /**
     * Validates browser-facing F1 read-only request via C13 gateway guard (default disabled -> 503).
     *
     * @param array<string, string> $headers
     * @return array{
     *   allowed: true,
     *   operation: string,
     *   canonical_operation: string,
     *   upstream_method: string,
     *   upstream_path: string,
     *   expected_accept: string,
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
        ?string $installationId = null,
    ): array {
        return $this->f1GatewayGuard->authorizeBeforeForward(
            $method,
            $path,
            $headers,
            $sessionId,
            $expectedCsrfToken,
            $installationId,
        );
    }

    /**
     * Browser-facing F1 read-only gateway entry point (`C16a`, `Z260`).
     *
     * Verifies CRM session, Origin allowlist, Host authority match, Fetch Metadata, CSRF (for POST),
     * installation binding, forbidden client/forwarding headers, and closed F1 routes BEFORE touching
     * any C15 context, resolver, issuer, replay journal, or upstream transport.
     *
     * @param array<string, string> $headers
     * @return array{
     *   status: int,
     *   operation: string,
     *   target: string,
     *   body: string,
     *   kid: string,
     *   jti: string,
     *   confirmation_expires_at_unix: int,
     *   obo_expires_at_unix: int,
     *   versions: array{
     *     crm_policy_epoch: int,
     *     aifina_policy_epoch: int,
     *     rev_epoch: int,
     *     role_epoch: int,
     *     app_seat_epoch: int,
     *     assignment_version: int,
     *     app_grant_epoch: int,
     *     mapping_version: int
     *   }
     * }
     */
    #[\NoDiscard]
    public function executeBrowserF1Read(
        string $contextHandle,
        OperationContext $ctx,
        string $method,
        string $path,
        array $headers,
        ?string $sessionId,
        ?string $expectedCsrfToken,
        string $rawBody = '',
        ?string $installationId = null,
        string $queryString = '',
    ): array {
        $authorized = $this->f1GatewayGuard->authorizeBeforeForward(
            $method,
            $path,
            $headers,
            $sessionId,
            $expectedCsrfToken,
            $installationId,
        );

        if (
            $queryString !== ''
            && (
                str_starts_with($queryString, '?')
                || str_contains($queryString, '#')
                || preg_match('/[\r\n\0]/', $queryString) === 1
            )
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sibling.route_forbidden',
                detail: 'Invalid query string in browser F1 request.',
                httpStatusOverride: 403,
            );
        }

        $target = $queryString !== ''
            ? $authorized['upstream_path'].'?'.$queryString
            : $authorized['upstream_path'];

        return $this->executeDelegatedRead(
            contextHandle: $contextHandle,
            ctx: $ctx,
            method: $authorized['upstream_method'],
            target: $target,
            rawBody: $rawBody,
        );
    }

    /**
     * Strict closed-table F1 read entry point (`C16b`, `Z260`, `Z264`).
     *
     * Builds the upstream path and canonical query string **on the server** from typed parameters,
     * checks browser guard, validates query/body schemas & anti-command rules, verifies access to
     * deal `D` BEFORE any C15 call, enforces exact response `Content-Type` and schema (`aifina.ui/v2`),
     * and discards any late response if scope or versions changed while in flight.
     *
     * @param array<string, string> $headers
     * @param array<string, string> $pathParams
     * @param array<string, string|int> $queryParams
     * @return array{
     *   status: int,
     *   operation: string,
     *   method: 'GET'|'POST',
     *   target: string,
     *   content_type: string,
     *   response_schema: string,
     *   body: string,
     *   data: ?array<string, mixed>,
     *   kid: string,
     *   jti: string,
     *   versions: array{
     *     crm_policy_epoch: int,
     *     aifina_policy_epoch: int,
     *     rev_epoch: int,
     *     role_epoch: int,
     *     app_seat_epoch: int,
     *     assignment_version: int,
     *     app_grant_epoch: int,
     *     mapping_version: int
     *   }
     * }
     */
    #[\NoDiscard]
    public function executeF1RouteOperation(
        string $contextHandle,
        OperationContext $ctx,
        string $operation,
        array $headers,
        ?string $sessionId,
        ?string $expectedCsrfToken,
        array $pathParams = [],
        array $queryParams = [],
        string $rawBody = '',
        ?string $installationId = null,
        ?string $expectedSnapshot = null,
        ?string $expectedOrgId = null,
        ?string $expectedRole = null,
    ): array {
        $startedAt = hrtime(true);
        $correlationId = $ctx->operationId->value;
        $appSlug = 'aifina';
        $placementCode = 'f1_route_table';

        try {
            // 1. Build server-side URL strictly from the closed route table (never proxy arbitrary URLs).
            $built = SiblingF1ReadRouteRegistry::buildServerTarget($operation, $pathParams, $queryParams);

            // 2. Enforce C16a browser session, Origin, Host, Fetch Metadata, CSRF, installation, and headers BEFORE C15.
            $_ = $this->f1GatewayGuard->authorizeBeforeForward(
                $built['method'],
                $built['path'],
                $headers,
                $sessionId,
                $expectedCsrfToken,
                $installationId,
            );

            // 3. Validate request body (empty on GET, size cap, duplicate-free JCS, zeroFloat, filters/sorts, anti-command).
            $validatedBody = SiblingF1ReadRouteRegistry::validateRequestBody($built['operation'], $rawBody, $expectedSnapshot);

            $dealUuid = $built['deal_uuid'] ?? $validatedBody['deal_uuid'];
            $routeMeta = SiblingF1ReadRouteRegistry::findByOperation($built['operation']);
            if ($routeMeta !== null && $routeMeta['deal_scoped']) {
                if ($dealUuid === null || $this->dealAccessChecker === null) {
                    throw new DomainProblem(
                        category: ProblemCategory::NotFound,
                        errorCode: 'sibling.deal_not_found',
                        detail: 'Deal scope is hidden, missing, or deal access verifier is unconfigured.',
                        httpStatusOverride: 404,
                    );
                }
                $allowedDeal = false;
                try {
                    $allowedDeal = ($this->dealAccessChecker)($ctx, $dealUuid, $built['operation']);
                } catch (Throwable) {
                    $allowedDeal = false;
                }
                if (! $allowedDeal) {
                    throw new DomainProblem(
                        category: ProblemCategory::NotFound,
                        errorCode: 'sibling.deal_not_found',
                        detail: 'Deal is hidden or inaccessible for the active scope.',
                        httpStatusOverride: 404,
                    );
                }
            }

            // 4. Snapshot pre-flight scope/version state for late-response discard.
            $preEntry = $this->oboContexts[$contextHandle] ?? null;
            if ($preEntry !== null) {
                $appSlug = $preEntry['app_slug'];
                $placementCode = $preEntry['placement_code'];
            }
            $preCompany = $ctx->activeCompanyId?->value;
            $preRole = $ctx->activeRoleId?->value;
            $prePolicy = $ctx->policyEpoch;
            $preContextVersions = $preEntry !== null ? [
                'crm_policy_epoch' => $preEntry['crm_policy_epoch'],
                'aifina_policy_epoch' => $preEntry['aifina_policy_epoch'],
                'rev_epoch' => $preEntry['rev_epoch'],
                'role_epoch' => $preEntry['role_epoch'],
                'app_seat_epoch' => $preEntry['app_seat_epoch'],
                'assignment_version' => $preEntry['assignment_version'],
                'app_grant_epoch' => $preEntry['app_grant_epoch'],
            ] : null;

            // 5. Execute C15b delegated read with server-built target & canonical JCS body.
            try {
                $result = $this->executeDelegatedRead(
                    contextHandle: $contextHandle,
                    ctx: $ctx,
                    method: $built['method'],
                    target: $built['target'],
                    rawBody: $validatedBody['canonical_body'],
                );
                $responseHeaders = $this->lastResponseHeaders;
            } finally {
                $this->lastResponseHeaders = [];
            }

            // 6. Strictly require response Content-Type to match the closed route table.
            SiblingF1ReadRouteRegistry::assertResponseContentType($built['operation'], $responseHeaders, requireHeader: true);

            // 7. Re-check live state post-flight: discard late response if scope or versions shifted in flight (Z264).
            $postLive = $this->resolveLiveStateForRead($contextHandle, $ctx, $appSlug, $placementCode, $correlationId, $startedAt);
            if (
                $preCompany === null
                || $preRole === null
                || ! hash_equals($preCompany, $postLive['active_company_id'])
                || ! hash_equals($preRole, $postLive['active_role_id'])
                || $postLive['policy_epoch'] !== $prePolicy
                || ($preContextVersions !== null && (
                    $postLive['policy_epoch'] !== $preContextVersions['crm_policy_epoch']
                    || ($postLive['aifina_policy_epoch'] ?? null) !== $preContextVersions['aifina_policy_epoch']
                    || $postLive['rev_epoch'] !== $preContextVersions['rev_epoch']
                    || $postLive['role_epoch'] !== $preContextVersions['role_epoch']
                    || $postLive['app_seat_epoch'] !== $preContextVersions['app_seat_epoch']
                    || $postLive['assignment_version'] !== $preContextVersions['assignment_version']
                    || $postLive['app_grant_epoch'] !== $preContextVersions['app_grant_epoch']
                ))
                || ($postLive['mapping_version'] ?? null) !== $result['versions']['mapping_version']
            ) {
                $this->closeContext($contextHandle, 'sibling.response_scope_changed');
                throw new DomainProblem(
                    category: ProblemCategory::PreconditionFailed,
                    errorCode: 'sibling.response_scope_changed',
                    detail: 'Active scope or version changed while F1 read was in flight; response discarded.',
                    httpStatusOverride: 409,
                );
            }

            // 8. Validate response payload contract (schema aifina.ui/v2, zero commands/foreign fields, scope, snapshot, <= 50 rows).
            $decodedData = SiblingF1ReadRouteRegistry::validateResponsePayload(
                operation: $built['operation'],
                body: $result['body'],
                expectedDealUuid: $dealUuid,
                expectedOrgId: $expectedOrgId,
                expectedRole: $expectedRole,
                expectedSnapshot: $expectedSnapshot ?? $validatedBody['snapshot'],
            );

            return [
                'status' => $result['status'],
                'operation' => $built['operation'],
                'method' => $built['method'],
                'target' => $built['target'],
                'content_type' => $built['accept'],
                'response_schema' => $built['response_schema'],
                'body' => $result['body'],
                'data' => $decodedData,
                'kid' => $result['kid'],
                'jti' => $result['jti'],
                'versions' => $result['versions'],
            ];
        } catch (DomainProblem $e) {
            // Log ONLY refusal code and metadata — zero request/response bodies, amounts, or tokens.
            $this->emitLog($correlationId, 'sibling.f1_route.'.$operation, 'denied', $e->errorCode, null, $ctx, $appSlug, $placementCode, null, $startedAt);
            throw $e;
        }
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
     *   aifina_policy_epoch: ?int,
     *   mapping_version?: int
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
        if (! is_int($aifinaEpoch) || $aifinaEpoch < 1) {
            $this->failExchangeClosed($exchangeId, 'auth.sibling_aifina_epoch_unknown', $correlationId, $ctx, $appSlug, $placementCode, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_aifina_epoch_unknown',
                detail: 'Aifina policy epoch is unknown, zero, or missing (never copy CRM policy_epoch).',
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

    /**
     * @return array{method: string, regex: string, operation: string, accept: string}|null
     */
    private static function matchDelegatedReadRule(string $method, string $path): ?array
    {
        $matched = SiblingF1ReadRouteRegistry::matchMethodAndPath($method, $path);
        if ($matched === null) {
            return null;
        }

        return [
            'method' => $matched['method'],
            'regex' => $matched['regex'],
            'operation' => $matched['operation'],
            'accept' => $matched['accept'],
        ];
    }

    /**
     * @return array{0: string, 1: string} `[path, exactTarget]`
     */
    private function parseAndValidateTarget(string $target): array
    {
        if (
            $target === ''
            || ! str_starts_with($target, '/')
            || str_contains($target, '#')
            || str_contains($target, "\0")
            || str_contains($target, "\r")
            || str_contains($target, "\n")
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sibling.route_forbidden',
                detail: 'Invalid delegated read target.',
                httpStatusOverride: 403,
            );
        }

        $qPos = strpos($target, '?');
        $path = $qPos === false ? $target : substr($target, 0, $qPos);

        if (
            $path === ''
            || ! str_starts_with($path, '/')
            || str_contains($path, '..')
            || str_contains($path, '//')
            || str_contains($path, '\\')
            || preg_match('/%2e|%2f|%5c/i', $path) === 1
        ) {
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'sibling.route_forbidden',
                detail: 'Invalid or smuggled delegated read path.',
                httpStatusOverride: 403,
            );
        }

        return [$path, $target];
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
     *   aifina_policy_epoch: ?int,
     *   mapping_version?: int
     * }
     */
    private function resolveLiveStateForRead(
        string $contextHandle,
        OperationContext $ctx,
        string $appSlug,
        string $placementCode,
        string $correlationId,
        int $startedAt,
    ): array {
        try {
            return ($this->liveStateResolver)($ctx);
        } catch (Throwable) {
            $this->closeContext($contextHandle, 'auth.sibling_resolver_unavailable');
            $this->emitLog($correlationId, 'sibling.delegated_read', 'revoked', 'auth.sibling_resolver_unavailable', $contextHandle, $ctx, $appSlug, $placementCode, null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_resolver_unavailable',
                detail: 'Live sibling version/assignment resolver is unavailable; delegation closed.',
                httpStatusOverride: 503,
            );
        }
    }

    /**
     * @param array{
     *   company_id: string,
     *   active_role_id: string,
     *   installed_app_id: string,
     *   app_seat_allocation_id: string,
     *   rev_epoch: int,
     *   crm_policy_epoch: int,
     *   aifina_policy_epoch: int,
     *   role_epoch: int,
     *   app_seat_epoch: int,
     *   assignment_version: int,
     *   app_grant_epoch: int,
     *   app_slug: string,
     *   placement_code: string
     * } $entry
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
     *   aifina_policy_epoch: ?int,
     *   mapping_version?: int
     * } $live
     */
    private function assertPositiveReadVersions(
        string $contextHandle,
        array $entry,
        array $live,
        OperationContext $ctx,
        string $operation,
        string $correlationId,
        int $startedAt,
    ): void {
        $aifinaEpoch = $live['aifina_policy_epoch'] ?? null;
        if (! is_int($aifinaEpoch) || $aifinaEpoch < 1) {
            $this->closeContext($contextHandle, 'auth.sibling_aifina_epoch_unknown');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_aifina_epoch_unknown', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_aifina_epoch_unknown',
                detail: 'Aifina policy epoch is unknown or non-positive; delegation closed.',
                httpStatusOverride: 503,
            );
        }
        $seatExpiry = $this->parseUtcTimestamp($live['seat_expires_at']);
        if (
            $seatExpiry === null
            || $seatExpiry <= $this->nowUtc()
            || ! hash_equals($entry['company_id'], $live['active_company_id'])
            || ! hash_equals($entry['active_role_id'], $live['active_role_id'])
            || ! hash_equals($entry['installed_app_id'], $live['installed_app_id'])
            || ! hash_equals($entry['app_seat_allocation_id'], $live['app_seat_allocation_id'])
        ) {
            $this->closeContext($contextHandle, 'auth.sibling_delegation_revoked');
            throw new DomainProblem(
                category: ProblemCategory::Authorization,
                errorCode: 'auth.sibling_delegation_revoked',
                detail: 'Live company, role, seat allocation, or expiry changed during delegated read.',
                httpStatusOverride: 403,
            );
        }
        if (
            $live['policy_epoch'] < 1
            || $live['policy_epoch'] !== $entry['crm_policy_epoch']
            || $aifinaEpoch !== $entry['aifina_policy_epoch']
            || $live['rev_epoch'] < 1
            || $live['rev_epoch'] !== $entry['rev_epoch']
            || $live['role_epoch'] < 1
            || $live['role_epoch'] !== $entry['role_epoch']
            || $live['app_seat_epoch'] < 1
            || $live['app_seat_epoch'] !== $entry['app_seat_epoch']
            || $live['assignment_version'] < 1
            || $live['assignment_version'] !== $entry['assignment_version']
            || $live['app_grant_epoch'] < 1
            || $live['app_grant_epoch'] !== $entry['app_grant_epoch']
        ) {
            $this->closeContext($contextHandle, 'auth.policy_epoch_stale');
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'auth.policy_epoch_stale',
                detail: 'Independent CRM, Aifina, role, seat, grant, or assignment version changed during delegated read.',
                context: ['wire_code' => 'axioma.auth.policy_epoch_stale'],
                httpStatusOverride: 409,
            );
        }
    }

    /**
     * @return array<string, string>
     */
    private function resolveVerifyingKeysOrClose(
        string $contextHandle,
        OperationContext $ctx,
        string $appSlug,
        string $placementCode,
        string $operation,
        string $correlationId,
        int $startedAt,
    ): array {
        if ($this->verifyingKeysProvider === null) {
            $this->closeContext($contextHandle, 'auth.sibling_verifying_keys_unavailable');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_verifying_keys_unavailable', $contextHandle, $ctx, $appSlug, $placementCode, null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_verifying_keys_unavailable',
                detail: 'Pinned sibling verifying keys provider is not configured; delegation closed.',
                httpStatusOverride: 503,
            );
        }

        try {
            $keys = ($this->verifyingKeysProvider)();
        } catch (Throwable) {
            $this->closeContext($contextHandle, 'auth.sibling_verifying_keys_unavailable');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_verifying_keys_unavailable', $contextHandle, $ctx, $appSlug, $placementCode, null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_verifying_keys_unavailable',
                detail: 'Failed to load pinned sibling verifying keys; delegation closed.',
                httpStatusOverride: 503,
            );
        }

        if ($keys === []) {
            $this->closeContext($contextHandle, 'auth.sibling_verifying_keys_unavailable');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_verifying_keys_unavailable', $contextHandle, $ctx, $appSlug, $placementCode, null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_verifying_keys_unavailable',
                detail: 'Pinned sibling verifying key ring is empty; delegation closed.',
                httpStatusOverride: 503,
            );
        }

        return $keys;
    }

    /**
     * @param array{
     *   profile: string,
     *   method: string,
     *   operation: string,
     *   target: string,
     *   body_sha256: string,
     *   mapping_version: int,
     *   assignment_epoch: int,
     *   seat_allocation_id: string,
     *   seat_epoch: int
     * } $expected
     */
    private function assertRequestBindingExact(
        mixed $actual,
        array $expected,
        string $contextHandle,
        OperationContext $ctx,
        string $appSlug,
        string $placementCode,
        string $operation,
        string $correlationId,
        int $startedAt,
    ): void {
        if (! is_array($actual) || array_is_list($actual)) {
            $this->closeBindingMismatch($contextHandle, $ctx, $appSlug, $placementCode, $operation, $correlationId, $startedAt, 'missing or non-object request_binding');
        }

        $actualKeys = array_map(strval(...), array_keys($actual));
        sort($actualKeys);
        $expectedKeys = self::ALLOWED_BINDING_KEYS;
        sort($expectedKeys);
        if ($actualKeys !== $expectedKeys) {
            $this->closeBindingMismatch($contextHandle, $ctx, $appSlug, $placementCode, $operation, $correlationId, $startedAt, 'unexpected or missing request_binding fields');
        }

        foreach ($expected as $field => $expectedValue) {
            if (! array_key_exists($field, $actual) || $actual[$field] !== $expectedValue) {
                $this->closeBindingMismatch($contextHandle, $ctx, $appSlug, $placementCode, $operation, $correlationId, $startedAt, sprintf('request_binding.%s mismatch', $field));
            }
        }
    }

    private function closeBindingMismatch(
        string $contextHandle,
        OperationContext $ctx,
        string $appSlug,
        string $placementCode,
        string $operation,
        string $correlationId,
        int $startedAt,
        string $detail,
    ): never {
        $this->closeContext($contextHandle, 'auth.sibling_binding_mismatch');
        $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_binding_mismatch', $contextHandle, $ctx, $appSlug, $placementCode, null, $startedAt);
        throw new DomainProblem(
            category: ProblemCategory::Authorization,
            errorCode: 'auth.sibling_binding_mismatch',
            detail: sprintf('Message 3 confirmation request_binding rejected: %s.', $detail),
            httpStatusOverride: 403,
        );
    }

    private function pruneEmittedJtis(int $nowMs): void
    {
        foreach ($this->emittedConfirmationJtis as $seenJti => $expiresAtMs) {
            if ($expiresAtMs <= $nowMs) {
                unset($this->emittedConfirmationJtis[$seenJti]);
            }
        }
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

    /**
     * Verifies authoritative SSO `app_grant_epoch` and installation readability regardless of webhook delivery (`C36a`).
     *
     * @param array{
     *   account_id: string,
     *   installed_app_id: string,
     *   app_slug: string,
     *   placement_code: string,
     *   sso_app_grant_epoch: int
     * } $entry
     */
    private function assertSsoGrantAndInstallationActive(
        string $contextHandle,
        array $entry,
        OperationContext $ctx,
        string $operation,
        string $correlationId,
        int $startedAt,
    ): void {
        try {
            $isReadable = $this->ssoService->isInstalledAppReadable($entry['account_id'], $entry['app_slug'], $entry['installed_app_id']);
        } catch (Throwable) {
            $this->closeContext($contextHandle, 'auth.sibling_grant_state_unavailable');
            $this->emitLog($correlationId, $operation, 'unavailable', 'auth.sibling_grant_state_unavailable', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_grant_state_unavailable',
                detail: 'Sibling application installation state is unavailable; disputed delegation closed (fail closed).',
                httpStatusOverride: 503,
            );
        }

        if (! $isReadable) {
            $this->closeContext($contextHandle, 'vertical_host.app_not_active');
            $this->emitLog($correlationId, $operation, 'revoked', 'vertical_host.app_not_active', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::PreconditionFailed,
                errorCode: 'vertical_host.app_not_active',
                detail: 'Sibling application installation is no longer active/readable; delegation closed.',
                httpStatusOverride: 409,
            );
        }

        try {
            $currentGrantEpoch = $this->ssoService->currentAppGrantEpoch($entry['account_id'], $entry['installed_app_id']);
        } catch (Throwable) {
            $this->closeContext($contextHandle, 'auth.sibling_grant_state_unavailable');
            $this->emitLog($correlationId, $operation, 'unavailable', 'auth.sibling_grant_state_unavailable', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Unavailable,
                errorCode: 'auth.sibling_grant_state_unavailable',
                detail: 'Sibling app grant epoch state is unavailable; disputed delegation closed (fail closed).',
                httpStatusOverride: 503,
            );
        }

        if ($currentGrantEpoch > $entry['sso_app_grant_epoch']) {
            $this->closeContext($contextHandle, 'auth.sibling_grant_epoch_revoked');
            $this->emitLog($correlationId, $operation, 'revoked', 'auth.sibling_grant_epoch_revoked', $contextHandle, $ctx, $entry['app_slug'], $entry['placement_code'], null, $startedAt);
            throw new DomainProblem(
                category: ProblemCategory::Authentication,
                errorCode: 'auth.sibling_grant_epoch_revoked',
                detail: 'Sibling app grant epoch advanced since delegation opened; old grant closed regardless of webhook delivery.',
                context: [
                    'issued_epoch' => $entry['sso_app_grant_epoch'],
                    'current_epoch' => $currentGrantEpoch,
                ],
                httpStatusOverride: 401,
            );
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
