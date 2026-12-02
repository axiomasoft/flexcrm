<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Audit\Infrastructure\Security;

use FlexChassis\Kernel\Database\TenantSqlTransaction;
use FlexChassis\Runtime\Tenancy\CellProcessScope;
use FlexChassis\Wire\Server\AuthzSnapshot;
use FlexChassis\Wire\Server\PgAccessEpochFence;
use FlexChassis\Wire\Server\PolicyEpochDriftException;
use FlexChassis\Wire\Server\WireActiveSession;
use FlexChassis\Wire\Signing\WireContext;
use FlexChassis\Wire\Signing\WireHeaderConfig;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\Audit\Domain\ActiveAuditRole;
use Illuminate\Database\ConnectionInterface;
use InvalidArgumentException;
use JsonException;
use SodiumException;

/** Verifies an access-authority active-role proof and checks the DB policy epoch fence. */
final readonly class PgAuditRoleProofResolver
{
    public function __construct(
        private AuditSignedGrant $proofs,
        private CellProcessScope $scopes,
        private PgAccessEpochFence $fence,
        private ConnectionInterface $db,
        private ?WireHeaderConfig $headers = null,
    ) {}

    public function resolve(string $token, ?string $requiredPermission = 'audit.log.view'): ActiveAuditRole
    {
        try {
            $grant = $this->proofs->verify($token, 'flexcrm-audit-access+jwt', 'access-verification.json', 60);
            if (!is_array($grant['context'] ?? null) || !is_array($grant['visible_company_ids'] ?? null)
                || !is_array($grant['permissions'] ?? null)
                || ($requiredPermission !== null && !in_array($requiredPermission, $grant['permissions'], true))) {
                throw new InvalidArgumentException('The active role lacks the required audit permission.');
            }
            $headers = $this->headers ?? new WireHeaderConfig(
                'FlexCrm',
                'feed',
                ['central', 'crm', 'files', 'messenger', 'feed', 'ai', 'comms'],
                'central',
                signatureSuffix: 'Context-Sig',
                scopeIdClaim: 'company_id',
                scopeModeClaim: 'company_mode',
            );
            $identity = WireContext::fromClaims($grant['context'], $headers);
            if (!in_array($identity->audienceCell, ['comms', 'feed'], true) || $identity->activeRoleId === null) {
                throw new InvalidArgumentException('Invalid audit proof audience or role.');
            }
            $session = WireActiveSession::from($grant['session_key'] ?? null, $grant['channel'] ?? null, deniedErrorCode: 'audit_session_denied');
            $scope = $this->scopes->forIdentity($identity, $grant['visible_company_ids'], 150);
            $snapshot = new AuthzSnapshot($identity->policyEpoch, $identity->roleRevision, $identity->accessEpoch, $identity->orgEpoch);
            TenantSqlTransaction::run($this->db, $scope,
                fn (ConnectionInterface $db) => $this->fence->assertCurrent($db, $identity, $session, $snapshot));

            return new ActiveAuditRole($scope, $identity->activeRoleId, $grant['permissions']);
        } catch (InvalidArgumentException | JsonException | SodiumException | PolicyEpochDriftException | WireError $error) {
            throw new InvalidArgumentException($error->getMessage(), 0, $error);
        }
    }
}
