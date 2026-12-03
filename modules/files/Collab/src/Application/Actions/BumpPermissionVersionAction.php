<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use FlexChassis\Kernel\Database\ScopedDatabasePort;
use FlexChassis\Kernel\Problem\DomainProblem;
use FlexChassis\Kernel\Problem\ProblemCategory;
use FlexCrm\Modules\Collab\Application\Dtos\BumpPermissionVersionInput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Contracts\PermissionVersionBumper;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;
use Illuminate\Database\QueryException;
use InvalidArgumentException;

#[Operation(id: 'files.acl.bump_permission_version', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Bump collaboration permission version fence')]
#[ExposeWire(path: '/internal/v1/files/acl/bump-permission-version', allowedCallers: ['crm', 'central'], mutation: true)]
final readonly class BumpPermissionVersionAction
{
    public const string PATH = '/internal/v1/files/acl/bump-permission-version';
    public const string OPERATION = 'files.acl.bump_permission_version';

    public function __construct(
        private ScopedDatabasePort $transactions,
        private PermissionVersionBumper $versions,
    ) {}

    #[\NoDiscard]
    public function execute(BumpPermissionVersionInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $company = (string) $ctx->activeCompanyId;
        if (!PermissionScope::isUuid($company)) {
            throw new DomainProblem(ProblemCategory::Authorization, 'issuer_forbidden', 'A verified company scope is required.', httpStatusOverride: 403);
        }

        try {
            $scope = PermissionScope::forVector($in->scopeVector, $in->targetId, $in->scopeVector === 'subject' ? 'org_user' : null);
        } catch (InvalidArgumentException) {
            throw new DomainProblem(ProblemCategory::Validation, 'invalid_permission_scope', 'Invalid collaboration permission scope.', httpStatusOverride: 422);
        }

        $changed = $this->transactions->run(function () use ($company, $scope) {
            $db = $this->transactions->connection();
            $db->selectOne("SELECT pg_catalog.set_config('vaulter.tenant_id', ?, true)", [$company], false);
            try {
                return $this->versions->bump($db, $company, $scope, waitForFence: false);
            } catch (QueryException $failure) {
                if ((string) $failure->getCode() !== '55P03') {
                    throw $failure;
                }
                throw new DomainProblem(ProblemCategory::Conflict, 'collaboration_fence_busy', 'Retry the collaboration permission bump.', retryable: true, httpStatusOverride: 409);
            }
        });

        return new CollabPayloadOutput([
            'scope_key' => $scope->key(),
            'version' => $changed->version,
        ]);
    }
}
