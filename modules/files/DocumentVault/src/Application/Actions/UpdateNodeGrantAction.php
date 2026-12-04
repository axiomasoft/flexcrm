<?php

declare(strict_types=1);

namespace FlexCrm\Modules\DocumentVault\Application\Actions;

use Closure;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\DriveRepository;
use FlexCrm\Modules\DocumentVault\Domain\Contracts\NodeRepository;
use FlexCrm\Modules\DocumentVault\Domain\Guards\FlexCrmDrivePermissionGuard;
use FlexCrm\Modules\DocumentVault\Domain\Problems\DocumentVaultProblems;
use FlexCrm\Sdk\Attributes\ExposeMcp;
use FlexCrm\Sdk\Attributes\ExposeRest;
use FlexCrm\Sdk\Attributes\ExposeWire;
use FlexCrm\Sdk\Attributes\HitlPolicy;
use FlexCrm\Sdk\Attributes\HttpMethod;
use FlexCrm\Sdk\Attributes\IdempotencyPolicy;
use FlexCrm\Sdk\Attributes\Operation;
use FlexCrm\Sdk\Attributes\RequiresEntitlement;
use FlexCrm\Sdk\Attributes\RequiresPermission;
use FlexCrm\Sdk\Operations\OperationContext;

/**
 * Updates node ACL grant or TTL-bounded external link (`files.nodes.update_grant`, MCP `files_update_node_grant`),
 * enforcing AlwaysTwoPhase HITL ConfirmationGate (`at1:`).
 */
#[Operation(
    id: 'files.nodes.update_grant',
    mutation: true,
    idempotency: IdempotencyPolicy::REQUIRED_JCS_24H,
    hitl: HitlPolicy::REQUIRED_CONFIRMATION_GATE,
    summary: 'Update a node ACL grant or TTL-bounded external share link with mandatory HITL confirmation.',
)]
#[ExposeRest(method: HttpMethod::PATCH, path: '/api/v1/files/nodes/{nodeId}/grants')]
#[ExposeWire(
    path: '/internal/v1/files/nodes/update-grant',
    allowedCallers: ['files', 'crm', 'ai'],
    mutation: true,
)]
#[ExposeMcp(
    name: 'files_update_node_grant',
    description: 'Change one node grant following human confirmation and a live manage-permissions check.',
    destructiveHint: true,
    idempotentHint: true,
)]
#[RequiresPermission('files.acl.manage')]
#[RequiresEntitlement(featureKey: 'files.core.enabled', appSlot: 'plan:base')]
final readonly class UpdateNodeGrantAction
{
    public const string OPERATION_ID = 'files.nodes.update_grant';
    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /** @var list<string> */
    private const array SUBJECT_KINDS = ['org_user', 'acc_role', 'org_department', 'external_link'];

    /** @var list<string> */
    private const array GRANT_ROLES = ['viewer', 'commenter', 'editor', 'organizer'];

    /**
     * @param ?Closure(OperationContext, string, string, string): bool $confirmationVerifier
     */
    public function __construct(
        private NodeRepository $nodes,
        private DriveRepository $drives,
        private FlexCrmDrivePermissionGuard $guard = new FlexCrmDrivePermissionGuard(),
        private ?Closure $confirmationVerifier = null,
        private ?string $confirmationSecret = null,
    ) {}

    #[\NoDiscard]
    public function execute(UpdateNodeGrantInput $input, OperationContext $ctx): UpdateNodeGrantOutput
    {
        if (preg_match(self::UUID_PATTERN, $input->nodeId) !== 1 || preg_match(self::UUID_PATTERN, $input->subjectId) !== 1) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Valid nodeId and subjectId UUIDs are required.');
        }

        if (! in_array($input->subjectKind, self::SUBJECT_KINDS, true)) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Unsupported subjectKind.');
        }

        if (! in_array($input->grantRole, self::GRANT_ROLES, true)) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'Unsupported grantRole.');
        }

        if ($input->subjectKind === 'external_link' && ($input->externalShareTtlIso === null || trim($input->externalShareTtlIso) === '')) {
            throw DocumentVaultProblems::fromCode('validation_failed', 422, detail: 'External share links require a bounded TTL.');
        }

        $this->guard->assertConfirmationGate(
            ctx: $ctx,
            operationId: self::OPERATION_ID,
            payload: [
                'node_id' => strtolower($input->nodeId),
                'subject_kind' => $input->subjectKind,
                'subject_id' => strtolower($input->subjectId),
                'grant_role' => $input->grantRole,
                'external_share_ttl_iso' => $input->externalShareTtlIso,
            ],
            token: $input->confirmationToken,
            verifier: $this->confirmationVerifier,
            signingSecret: $this->confirmationSecret,
        );

        $companyId = $ctx->activeCompanyId?->value ?? throw DocumentVaultProblems::fromCode('scope_required', 403);
        $node = $this->nodes->findById($ctx->accountId->value, $companyId, $input->nodeId);
        if ($node === null) {
            throw DocumentVaultProblems::fromCode('node_not_found', 404);
        }

        $drive = $this->drives->findById($ctx->accountId->value, $companyId, (string) $node['drive_id']);
        if ($drive === null) {
            throw DocumentVaultProblems::fromCode('drive_not_found', 404, detail: 'Drive not found.');
        }

        $this->guard->assertCanReadNode($node, $ctx, $drive, 'manage_permissions');
        if ($input->subjectKind === 'external_link') {
            $profile = $this->guard->resolveProfile((string) ($drive['drive_profile'] ?? $drive['profile'] ?? 'entity_drive'));
            if ($profile->profileCode === FlexCrmDrivePermissionGuard::PROFILE_PERSONAL) {
                throw DocumentVaultProblems::fromCode('access_denied', 403, detail: 'PersonalDrive forbids external share links.');
            }
        }

        $updated = $this->nodes->updateGrant(
            accountId: $ctx->accountId->value,
            companyId: $companyId,
            nodeId: $input->nodeId,
            subjectKind: $input->subjectKind,
            subjectId: $input->subjectId,
            grantRole: $input->grantRole,
            externalShareTtlIso: $input->externalShareTtlIso,
        );

        return new UpdateNodeGrantOutput(
            nodeId: $input->nodeId,
            subjectKind: $input->subjectKind,
            subjectId: $input->subjectId,
            grantRole: $input->grantRole,
            externalShareTtlIso: $updated['external_share_ttl_iso'] ?? $input->externalShareTtlIso,
            outboxEvents: ['files.acl.effective_permissions_changed.v1', 'files.inheritance.changed.v1'],
        );
    }
}

final readonly class UpdateNodeGrantInput
{
    public function __construct(
        public string $nodeId,
        public string $subjectKind,
        public string $subjectId,
        public string $grantRole,
        public ?string $externalShareTtlIso = null,
        public ?string $confirmationToken = null,
    ) {}
}

final readonly class UpdateNodeGrantOutput
{
    /**
     * @param list<string> $outboxEvents
     */
    public function __construct(
        public string $nodeId,
        public string $subjectKind,
        public string $subjectId,
        public string $grantRole,
        public ?string $externalShareTtlIso,
        public array $outboxEvents,
    ) {}
}
