<?php

declare(strict_types=1);

namespace FlexCrm\Modules\Collab\Application\Actions;

use Closure;
use FlexCrm\Modules\Collab\Application\Dtos\BumpPermissionVersionInput;
use FlexCrm\Modules\Collab\Application\Dtos\CollabPayloadOutput;
use FlexCrm\Modules\Collab\Domain\Problems\CollabProblems;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionScope;
use FlexCrm\Modules\Collab\Domain\Revocation\PermissionVersionRunner;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Operations\OperationContext;
use InvalidArgumentException;

#[Operation(id: 'files.acl.bump_permission_version', mutation: true, idempotency: IdempotencyPolicy::OPTIONAL, summary: 'Bump collaboration permission version fence')]
#[ExposeWire(path: '/internal/v1/files/acl/bump-permission-version', allowedCallers: ['crm', 'central'], mutation: true)]
final readonly class BumpPermissionVersionAction
{
    public const string PATH = '/internal/v1/files/acl/bump-permission-version';
    public const string OPERATION = 'files.acl.bump_permission_version';
    public const string OUTBOX_EVENT = 'files.acl.effective_permissions_changed.v1';

    /**
     * @param ?Closure(string, array<string, mixed>): void $outboxPublisher
     */
    public function __construct(
        private PermissionVersionRunner $runner,
        private ?Closure $outboxPublisher = null,
    ) {}

    #[\NoDiscard]
    public function execute(BumpPermissionVersionInput $in, OperationContext $ctx): CollabPayloadOutput
    {
        $company = (string) $ctx->activeCompanyId;
        if (!PermissionScope::isUuid($company)) {
            throw CollabProblems::fromCode('issuer_forbidden', 403, detail: 'A verified company scope is required.');
        }

        try {
            $scope = PermissionScope::forVector($in->scopeVector, $in->targetId, $in->scopeVector === 'subject' ? 'org_user' : null);
        } catch (InvalidArgumentException) {
            throw CollabProblems::fromCode('invalid_permission_scope', 422, detail: 'Invalid collaboration permission scope.');
        }

        $changed = $this->runner->bump($company, $scope);

        if ($this->outboxPublisher !== null) {
            ($this->outboxPublisher)(self::OUTBOX_EVENT, [
                'account_id' => $ctx->accountId->value,
                'company_id' => $company,
                'scope_key' => $scope->key(),
                'version' => $changed->version,
            ]);
        }

        return new CollabPayloadOutput([
            'scope_key' => $scope->key(),
            'version' => $changed->version,
        ]);
    }
}
