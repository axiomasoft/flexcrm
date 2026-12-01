<?php

declare(strict_types=1);

namespace FlexCrm\Modules\AccessControl\Infrastructure\Wire;

use FlexChassis\Wire\Server\WireCall;
use FlexChassis\Wire\WireError;
use FlexCrm\Modules\AccessControl\Application\Data\AccessEvaluationContext;
use FlexCrm\Modules\AccessControl\Infrastructure\Repositories\PgAccessAuthorityRepository;
use FlexCrm\Modules\OrgStructure\Contracts\AccessProofContract;
use Illuminate\Database\Connection;

final readonly class CrmWireRoleProof implements AccessProofContract
{
    private function __construct(private WireCall $call, private object $session, private array $permissions) {}

    public static function resolve(Connection $db, PgAccessAuthorityRepository $authority, WireCall $call): self
    {
        $claims = $call->context;
        $context = new AccessEvaluationContext(
            $claims->accountId, $claims->incarnation, (string) $claims->companyId, $claims->companyMode,
            $claims->actorId, (string) $claims->activeRoleId, (string) $claims->activeRoleSlug,
            $claims->roleRevision, $claims->policyEpoch, $claims->accessEpoch, $claims->orgEpoch,
            $call->deadline->remainingMs(...), $call->deadline->statementTimeoutMs(...),
        );
        $session = $authority->wireRoleSession($db, $context)
            ?? throw new WireError('role_inactive', 403, 'The signed role no longer identifies a unique active session.');
        $permissions = [];
        foreach ($authority->fetchRoleMatrix($db, (string) $claims->activeRoleId) as $permission => $grant) {
            if ($grant['effect'] === 'allow') {
                $permissions[] = $permission;
            }
        }

        return new self($call, $session, $permissions);
    }

    public function allows(string $capability): bool { return in_array($capability, $this->permissions, true); }
    public function accountId(): string { return $this->call->context->accountId; }
    public function companyId(): string { return (string) $this->call->context->companyId; }
    public function actorId(): string { return $this->call->context->actorId; }
    public function roleId(): string { return (string) $this->call->context->activeRoleId; }
    public function principalType(): string { return 'assertion'; }
    public function principalId(): string { return $this->actorId(); }
    public function accessEpoch(): int { return $this->call->context->accessEpoch; }
    public function policyEpoch(): int { return $this->call->context->policyEpoch; }
    public function orgEpoch(): int { return $this->call->context->orgEpoch; }
    public function effectivePermissions(): array { return $this->permissions; }
    public function tokenAbilities(): array { return []; }
    public function sessionEpoch(): int { return (int) $this->session->session_epoch; }
    public function roleRevision(): int { return $this->call->context->roleRevision; }
    public function sessionKey(): string { return $this->session->session_key; }
    public function assignableRoleIds(): array { return []; }
    public function channel(): string { return $this->session->channel; }
}
